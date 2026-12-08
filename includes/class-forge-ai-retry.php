<?php
if (!defined('ABSPATH')) exit;

if (!class_exists('Forge_AI_Retry', false)) {

final class Forge_AI_Retry {

    /**
 * This copy's place among the copies on a site: the loader reads the highest. 1 = the copies before the loader;
 * 2 = the loader; 3 = begin tells a busy unit from one that cannot be kept.
 */
    const VERSION = 3;

    const WINDOW = 86400;
    /** What to wait when the server said «still running» without a figure. */
    const DEFAULT_WAIT = 30;
    /** How long an answered unit that another run joined stays, after the wait that run was given. */
    const JOIN_GRACE = 600;
    /** One sweep removes at most this many rows of abandoned units, and runs at most once in SWEEP_EVERY seconds. */
    const SWEEP_LIMIT = 50;
    const SWEEP_EVERY = 3600;
    /** Compare-and-set attempts before giving up on a row other processes keep rewriting. */
    const ATTEMPTS = 5;

    /** @var string */
    private $prefix;
    /** @var callable */
    private $on_shutdown;
    /** @var array<string,bool> prefixes this process has swept (or tried to) */
    private static $swept = [];
    /**
 * @var array<string,string> lock rows this process holds => their token. The release at the end of the request
 * reads this and goes to the database only for a lock still held: after unlock it does nothing at all.
 */
    private static $held = [];
    /**
 * @var array<string,string> unit rows this instance made or joined => the token. A run of the caller that began
 * the unit is not another run joining it (a joined unit stays answered for a while).
 */
    private $mine = [];
    /**
 * @var array<string,int> unit rows this instance's begin called busy => the not_before it gave. Until a begin
 * of the unit answers otherwise, nothing goes out for it from here: its caller was told to send nothing.
 */
    private $waiting = [];

    /**
 * @param string $prefix Short product prefix of the key, letters and digits ('rfa').
 * @param callable|null $on_shutdown What registers a lock's release at the end of the request
 * (register_shutdown_function; a test passes its own).
 */
    public function __construct($prefix, $on_shutdown = null) {
        $prefix = preg_replace('/[^A-Za-z0-9]/', '', (string) $prefix);
        $this->prefix = $prefix !== '' ? $prefix : 'ai';
        $this->on_shutdown = is_callable($on_shutdown) ? $on_shutdown : 'register_shutdown_function';
    }

    private function row_name($unit) {
        return '_forge_ai_retry_' . $this->prefix . '_' . md5((string) $unit);
    }

    private function lock_row($name) {
        return '_forge_ai_retry_' . $this->prefix . '_lock_' . md5((string) $name);
    }

    private function kept_row($name) {
        return '_forge_ai_retry_' . $this->prefix . '_plan_' . md5((string) $name);
    }

    /** Where the earlier version kept an open unit (a transient). */
    private function legacy_name($unit) {
        return 'forge_ai_retry_' . $this->prefix . '_' . md5((string) $unit);
    }

    /**
 * The key and the figures of the open unit; a new unit when none is open.
 *
 * @param string $unit What one unit of work is (a post and action, a batch id).
 * @param array $payload The figures the request is built from.
 * @return array{key:string,payload:array,not_before:int,busy:bool} The three answers (kept, busy, unkept) and what
 * a caller does with each: the head of this file. Nothing goes out while not_before is ahead; key '' with
 * busy false is a unit that cannot be kept (no promise then).
 */
    public function begin($unit, array $payload) {
        $row  = $this->row_name($unit);
        $task = $this->open($unit, $payload);
        if ($task === 'busy') {
            // Other runs kept rewriting the unit: one of them is sending it under its key. Without a key this request
            // would be new work to the server, charged again: nothing goes out for it now.
            $this->waiting[$row] = time() + self::DEFAULT_WAIT;
            return ['key' => '', 'payload' => $payload, 'not_before' => $this->waiting[$row], 'busy' => true];
        }
        unset($this->waiting[$row]);
        if (!is_array($task)) {
            return ['key' => '', 'payload' => $payload, 'not_before' => 0, 'busy' => false];
        }
        return [
            'key'        => $this->key($unit, $task['state']),
            'payload'    => $task['state']['payload'],
            'not_before' => (int) $task['state']['not_before'],
            'busy'       => false,
        ];
    }

    /**
 * The wait a begin of this instance gave for the unit it called busy, at least a second; 0 when it gave none. It
 * stands until a begin of the unit answers otherwise: its caller sent nothing, whatever time its own requests took.
 */
    private function waiting_left($unit) {
        $row = $this->row_name($unit);
        return isset($this->waiting[$row]) ? max(1, $this->waiting[$row] - time()) : 0;
    }

    /**
 * @param string $unit
 * @param array $payload
 * @param callable $call function (array $payload, string $key): array|WP_Error
 * @return mixed What the call gave, or a WP_Error with the layer's code and sentence.
 */
    public function run($unit, array $payload, callable $call) {
        $told = $this->waiting_left($unit);
        if ($told > 0) {
            // This instance's begin called the unit busy: its caller sent nothing, and nothing is sent from here.
            return $this->in_progress($told);
        }
        $task = $this->open($unit, $payload);
        if ($task === 'busy') {
            // Other runs kept rewriting the unit: one of them is sending it now. Nothing is sent from here.
            return $this->in_progress(self::DEFAULT_WAIT);
        }
        if (!is_array($task)) {
            // Nowhere to keep the unit: no key, and so no promise.
            return $call($payload, '');
        }
        $state = $task['state'];
        $left  = (int) $state['not_before'] - time();
        if ($left > 0) {
            return $this->in_progress($left);
        }
        $result = $call($state['payload'], $this->key($unit, $state));

        if (!is_wp_error($result)) {
            $this->settle($task['row'], $state['token'], 'answer');
            if ($this->is_replay($result) && is_array($result)) {
                $result['credits']['charged'] = 0;
            }
            return $result;
        }

        $data   = $result->get_error_data();
        $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 0;

        if (self::not_run($result)) {
            $this->settle($task['row'], $state['token'], 'lost');
            return self::still_open($result);
        }
        if ($status === 409 && $result->get_error_message() === 'ai_in_progress') {
            $wait = is_array($data) && isset($data['retry_after']) && (int) $data['retry_after'] > 0 ? (int) $data['retry_after'] : self::DEFAULT_WAIT;
            $this->settle($task['row'], $state['token'], 'wait', $wait);
            return $this->in_progress($wait);
        }
        if ($status === 409 && $result->get_error_message() === 'idempotency_key_reused') {
            $this->settle($task['row'], $state['token'], 'close');
            return new WP_Error('ai_key_reused', __('Could not get the AI answer. Please try again.', 'langforge'));
        }
        if (self::is_lost_answer($result)) {
            $this->settle($task['row'], $state['token'], 'lost');
            return $this->lost($status);
        }
        $this->settle($task['row'], $state['token'], 'close');
        return $result;
    }

    /**
 * The open unit asked again in replay-only mode: `$call($payload, $key)` sends the unit's figures and key with
 * `X-Forge-Replay-Only: 1` (and without the caller's own refusal), and passes `replay_only: true` in the data of an
 * error whose answer carried that response header. Nothing is opened: no open unit, nothing is sent.
 *
 * an answer (200) -> given, the unit closed: a replay (charged 0), or the work an old server did
 * the ordinary way (it ignores the request header; charged as it says)
 * 409 ai_in_progress -> the unit waits `retry_after`, as run
 * lost answer -> the unit stays, as run
 * 404 replay_unknown (the mode) -> nothing is kept: the unit closed, null
 * 409 idempotency_key_reused -> the answer is unknown: the unit closed, null
 * refused before the work -> returned (the caller's own refusal, the server's 401/403); the unit stays
 * any other answer of the mode -> returned (a 400: the request was wrong); the unit stays
 * any other answer, no header -> an old server ran nothing: the unit stays, null
 * A unit that stays with no run sending it is left `lost`, so the next run sends it rather than joins it.
 *
 * @return mixed|null null when there is nothing to give: the caller's own refusal stands.
 */
    public function replay_only($unit, array $payload, callable $call) {
        $told = $this->waiting_left($unit);
        if ($told > 0) {
            return $this->in_progress($told); // called busy by this instance's begin, as run
        }
        $task = $this->open($unit, $payload, false);
        if ($task === 'busy') {
            return $this->in_progress(self::DEFAULT_WAIT);
        }
        if (!is_array($task)) {
            return null;
        }
        $state = $task['state'];
        $left  = (int) $state['not_before'] - time();
        if ($left > 0) {
            return $this->in_progress($left);
        }
        $result = $call($state['payload'], $this->key($unit, $state));

        if (!is_wp_error($result)) {
            $this->settle($task['row'], $state['token'], 'answer');
            if ($this->is_replay($result) && is_array($result)) {
                $result['credits']['charged'] = 0;
            }
            return $result;
        }
        $data   = $result->get_error_data();
        $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 0;
        $error  = $result->get_error_message();
        $mode   = is_array($data) && !empty($data['replay_only']);

        if (self::not_run($result)) {
            $this->settle($task['row'], $state['token'], 'lost');
            return self::still_open($result);
        }
        if ($status === 409 && $error === 'ai_in_progress') {
            $wait = is_array($data) && isset($data['retry_after']) && (int) $data['retry_after'] > 0 ? (int) $data['retry_after'] : self::DEFAULT_WAIT;
            $this->settle($task['row'], $state['token'], 'wait', $wait);
            return $this->in_progress($wait);
        }
        if ($status === 409 && $error === 'idempotency_key_reused') {
            $this->settle($task['row'], $state['token'], 'close');
            return null;
        }
        if (self::is_lost_answer($result)) {
            $this->settle($task['row'], $state['token'], 'lost');
            return $this->lost($status);
        }
        if ($mode && $status === 404 && $error === 'replay_unknown') {
            $this->settle($task['row'], $state['token'], 'close');
            return null;
        }
        // The mode refused the request itself, or an old server refused what it took for ordinary work: nothing ran,
        // and the answer the server may keep for the key is still there for a later repeat.
        $this->settle($task['row'], $state['token'], 'lost');
        return $mode ? self::still_open($result) : null;
    }

    private static function not_run($error) {
        $data = $error->get_error_data();
        if (is_array($data) && !empty($data['not_sent'])) {
            return true;
        }
        $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 0;
        return $status === 401 || $status === 403;
    }

    /** The error as it came, saying that the unit stays open. */
    private static function still_open($error) {
        $data = $error->get_error_data();
        $data = is_array($data) ? $data : ($data === null || $data === '' ? [] : ['data' => $data]);
        return new WP_Error($error->get_error_code(), $error->get_error_message(), ['unit_open' => true] + $data);
    }

    /** Close the unit by hand (a caller that ends the work some other way). */
    public function clear($unit) {
        unset($this->mine[$this->row_name($unit)], $this->waiting[$this->row_name($unit)]);
        if (self::db()) {
            global $wpdb;
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", $this->row_name($unit))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the layer's own row, never cached on purpose
        }
        if (function_exists('delete_transient')) {
            delete_transient($this->legacy_name($unit));
        }
    }

    /**
 * One holder at a time for work of several requests. Let go by unlock with the token, or at the end of the
 * request (a fatal error included); a holder that died without either is overtaken after $ttl seconds.
 *
 * @param string $name
 * @param int $ttl Longer than the work can take.
 * @return string|false The token; false while another holder has it; '' when there is nowhere to keep a lock (no
 * database): the caller goes on unguarded, as begin goes on without a key.
 */
    public function lock($name, $ttl) {
        if (!self::db()) {
            return '';
        }
        $row = $this->lock_row($name);
        for ($i = 0; $i < self::ATTEMPTS; $i++) {
            $token = $this->take($row, max(1, (int) $ttl));
            if ($token === false || $token === '') {
                return $token; // held by another; or the database refused the write (nowhere to keep it)
            }
            if (is_string($token)) {
                self::$held[$row] = $token;
                call_user_func($this->on_shutdown, [$this, 'release'], (string) $name, $token);
                return $token;
            }
        }
        return false;
    }

    /**
 * The holder keeps its lock $ttl seconds more from now (work that went on longer than it thought: a bought answer
 * still to be saved). Only while the row is still its own (compare-and-set on the token).
 */
    public function extend($name, $token, $ttl) {
        if (!self::db() || !is_string($token) || $token === '') {
            return false;
        }
        $row = $this->lock_row($name);
        for ($i = 0; $i < self::ATTEMPTS; $i++) {
            $raw = $this->read($row);
            $cur = self::decode($raw);
            if ($cur === null || !isset($cur['state']['token']) || $cur['state']['token'] !== $token) {
                return false;
            }
            $state = $cur['state'];
            $state['rev'] = self::rev();
            $next = self::encode($state, time() + max(1, (int) $ttl));
            if ($next === null) {
                return false;
            }
            if ($this->swap($row, $raw, $next)) {
                return true;
            }
        }
        return false;
    }

    /** Seconds until the lock is free at the latest; 0 when it is free now. */
    public function lock_left($name) {
        if (!self::db()) {
            return 0;
        }
        $cur = self::decode($this->read($this->lock_row($name)));
        return $cur === null ? 0 : max(0, $cur['expires'] - time());
    }

    /** Let go of the lock; only its holder can (the token lock gave). */
    public function unlock($name, $token) {
        if (!is_string($token) || $token === '') {
            return false;
        }
        $row = $this->lock_row($name);
        if (isset(self::$held[$row]) && self::$held[$row] === $token) {
            unset(self::$held[$row]);
        }
        if (!self::db()) {
            return false;
        }
        for ($i = 0; $i < self::ATTEMPTS; $i++) {
            $raw = $this->read($row);
            $cur = self::decode($raw);
            if ($cur === null || !isset($cur['state']['token']) || $cur['state']['token'] !== $token) {
                return false;
            }
            if ($this->drop($row, $raw)) {
                return true;
            }
        }
        return false;
    }

    /**
 * The release registered with the lock, run at the end of the request (a fatal error included): a lock this process
 * let go already asks nothing of the database, and a failure here never becomes an error of its own (the lock then
 * runs out after its time).
 */
    public function release($name, $token) {
        $row = $this->lock_row($name);
        if (!is_string($token) || !isset(self::$held[$row]) || self::$held[$row] !== $token) {
            return false;
        }
        try {
            return $this->unlock($name, $token);
        } catch (\Throwable $e) {
            unset(self::$held[$row]);
            return false;
        }
    }

    /**
 * Keep a value a later step is built on (a plan bought for a body still to come), $ttl seconds from now, in a row
 * of its own; stored again, the new value. The caller sets $ttl no shorter than the unit that needs the value.
 */
    public function store($name, $value, $ttl) {
        if (!self::db()) {
            return false;
        }
        $row = $this->kept_row($name);
        for ($i = 0; $i < self::ATTEMPTS; $i++) {
            $next = self::encode(['kept' => $value, 'rev' => self::rev()], time() + max(1, (int) $ttl));
            if ($next === null) {
                return false;
            }
            $in = $this->insert($row, $next);
            if ($in === null) {
                return false;
            }
            if ($in) {
                return true;
            }
            $raw = $this->read($row);
            if ($raw !== null && $this->swap($row, $raw, $next)) {
                return true;
            }
        }
        return false;
    }

    /** The kept value; null when none is kept or its time is over. */
    public function fetch($name) {
        if (!self::db()) {
            return null;
        }
        $row = $this->kept_row($name);
        $raw = $this->read($row);
        $cur = self::decode($raw);
        if ($cur === null || !array_key_exists('kept', $cur['state'])) {
            return null;
        }
        if ($cur['expires'] <= time()) {
            $this->drop($row, $raw);
            return null;
        }
        return $cur['state']['kept'];
    }

    public function forget($name) {
        if (!self::db()) {
            return false;
        }
        $row = $this->kept_row($name);
        for ($i = 0; $i < self::ATTEMPTS; $i++) {
            $raw = $this->read($row);
            if ($raw === null || $this->drop($row, $raw)) {
                return true;
            }
        }
        return false;
    }

    /** Is this the first answer given again (`replayed: true`)? */
    public function is_replay($result) {
        return is_array($result) && !empty($result['replayed']);
    }

    /** Credits this answer cost now: 0 for a replay, whatever the figures say. */
    public function charged($result) {
        if (!is_array($result) || $this->is_replay($result)) {
            return 0.0;
        }
        $c = $result['credits']['charged'] ?? ($result['charged'] ?? 0);
        return is_numeric($c) ? (float) $c : 0.0;
    }

    public static function is_lost_answer($error) {
        if (!is_wp_error($error)) {
            return false;
        }
        if ($error->get_error_code() === 'http_request_failed') {
            return true;
        }
        $data   = $error->get_error_data();
        $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 0;
        if ($status >= 200 && $status < 300) {
            return true;
        }
        if (in_array($status, [502, 503, 504, 520, 521, 522, 523, 524], true)) {
            return true;
        }
        return $status >= 500 && !(is_array($data) && array_key_exists('charged', $data));
    }

    private function lost($status) {
        return new WP_Error('ai_connection_lost', __('Could not get the AI answer. Try again — you will not be charged twice.', 'langforge'), ['status' => (int) $status, 'unit_open' => true]);
    }

    private function in_progress($wait) {
        $wait = max(1, (int) $wait);
        return new WP_Error(
            'ai_in_progress',
            sprintf(
                /* translators: %d: seconds to wait before trying again */
                _n('The previous request is still running. Try again in %d second — you will not be charged twice.', 'The previous request is still running. Try again in %d seconds — you will not be charged twice.', $wait, 'langforge'),
                $wait
            ),
            ['status' => 409, 'retry_after' => $wait, 'unit_open' => true]
        );
    }

    /* ── The unit ─────────────────────────────────────── */

    private function key($unit, array $state) {
        return $this->prefix . '-' . substr(hash('sha256', $state['token'] . '|' . $unit . '|' . json_encode($state['payload'])), 0, 40);
    }

    /**
 * The open unit, made or joined. With $make false nothing new is made (replay_only): only the open unit, or the
 * one the earlier version left in a transient.
 *
 * @return array{row:string,state:array}|string 'unkept': nowhere to keep it (no database, a write the database
 * refused, figures that cannot be stored); 'busy': others kept rewriting it; 'none': nothing open ($make off).
 */
    private function open($unit, array $payload, $make = true) {
        if (!self::db()) {
            return 'unkept';
        }
        $payload = self::snapshot($payload);
        if ($payload === null) {
            return 'unkept';
        }
        $row = $this->row_name($unit);
        for ($i = 0; $i < self::ATTEMPTS; $i++) {
            $now   = time();
            $fresh = $this->fresh($unit, $payload, $now);
            $value = self::encode($fresh['state'], (int) $fresh['state']['created'] + self::WINDOW);
            if ($value === null) {
                return 'unkept';
            }
            $may_make = $make || $fresh['legacy'];
            if ($may_make) {
                $in = $this->insert($row, $value);
                if ($in === null) {
                    return 'unkept'; // not a row of another run: the database refused the write
                }
                if ($in) {
                    return $this->made($unit, $row, $fresh);
                }
            }
            $raw = $this->read($row);
            if ($raw === null) {
                if (!$may_make) {
                    return 'none';
                }
                continue; // closed in between
            }
            $cur = self::decode($raw);
            if ($cur === null || $cur['expires'] <= $now || !self::is_unit($cur['state'])) {
                // Expired (or not a unit this layer can read): take it over.
                if (!$may_make) {
                    return 'none';
                }
                if ($this->swap($row, $raw, $value)) {
                    return $this->made($unit, $row, $fresh);
                }
                continue;
            }
            $state = $cur['state'];
            if (!empty($state['answered'])) {
                if (json_encode($state['payload']) === json_encode($payload)) {
                    $this->mine[$row] = $state['token'];
                    return ['row' => $row, 'state' => $state]; // the run that waited: same key, a replay
                }
                if (!$may_make) {
                    return 'none';
                }
                if ($this->swap($row, $raw, $value)) {
                    return $this->made($unit, $row, $fresh); // other figures: a new unit
                }
                continue;
            }
            // A unit whose answer was lost has no run sending it: this run sends it now (its answer closes the unit
            // unless another run joins meanwhile). Another run's unit being sent: joined, so that its answer stays
            // for this run. This run's own unit (made by its begin) is not joined by its run.
            $lost = !empty($state['lost']);
            if ($lost || (empty($state['joined']) && ($this->mine[$row] ?? null) !== $state['token'])) {
                if ($lost) {
                    $state['lost'] = false;
                } else {
                    $state['joined'] = true;
                }
                $state['rev'] = self::rev();
                $next = self::encode($state, $cur['expires']);
                if ($next === null || !$this->swap($row, $raw, $next)) {
                    continue;
                }
            }
            $this->mine[$row] = $state['token'];
            return ['row' => $row, 'state' => $state];
        }
        return 'busy';
    }

    /** A new unit, or the one the earlier version left open in a transient (so its key is the same). */
    private function fresh($unit, array $payload, $now) {
        $state = [
            'token'      => bin2hex(random_bytes(16)),
            'payload'    => $payload,
            'created'    => $now,
            'not_before' => 0,
            'joined'     => false,
            'lost'       => false,
            'answered'   => 0,
            'rev'        => self::rev(),
        ];
        $legacy = false;
        $old = function_exists('get_transient') ? get_transient($this->legacy_name($unit)) : false;
        if (is_array($old) && !empty($old['token']) && is_string($old['token']) && isset($old['payload']) && is_array($old['payload'])) {
            $created = (int) ($old['created'] ?? 0);
            $snap    = self::snapshot($old['payload']);
            if ($created > $now - self::WINDOW && $snap !== null) {
                $state['token']      = $old['token'];
                $state['payload']    = $snap;
                $state['created']    = min($created, $now);
                $state['not_before'] = (int) ($old['not_before'] ?? 0);
                $legacy = true;
            }
        }
        return ['state' => $state, 'legacy' => $legacy];
    }

    private function made($unit, $row, array $fresh) {
        $this->mine[$row] = $fresh['state']['token'];
        if ($fresh['legacy'] && function_exists('delete_transient')) {
            delete_transient($this->legacy_name($unit));
        }
        $this->sweep();
        return ['row' => $row, 'state' => $fresh['state']];
    }

    /**
 * What an outcome does to the unit this run sent: only while the row is still that unit (the same token).
 *
 * @param string $outcome 'answer' | 'wait' | 'close' | 'lost' (no run of the site sends it now)
 */
    private function settle($row, $token, $outcome, $wait = 0) {
        for ($i = 0; $i < self::ATTEMPTS; $i++) {
            $raw = $this->read($row);
            $cur = self::decode($raw);
            if ($cur === null || !self::is_unit($cur['state']) || $cur['state']['token'] !== $token) {
                return;
            }
            $state = $cur['state'];
            $now   = time();
            // The server keeps a key a day from the first request, not from this one: a unit it has forgotten goes.
            $end = (int) $state['created'] + self::WINDOW;
            if ($outcome === 'close' || $end <= $now || ($outcome === 'answer' && empty($state['joined']))) {
                if ($this->drop($row, $raw)) {
                    return;
                }
                continue;
            }
            $expires = $cur['expires'];
            if ($outcome === 'lost') {
                if (!empty($state['answered']) || !empty($state['lost'])) {
                    return;
                }
                $state['lost'] = true;
            } elseif ($outcome === 'wait') {
                $state['not_before'] = $now + max(1, (int) $wait);
                if (!empty($state['answered'])) {
                    $expires = min($end, max($expires, $state['not_before'] + self::JOIN_GRACE));
                }
            } else {
                if (!empty($state['answered'])) {
                    return; // answered already: its window stands
                }
                $state['answered'] = $now;
                $expires = min($end, max($now, (int) $state['not_before']) + self::JOIN_GRACE);
            }
            $state['rev'] = self::rev();
            $next = self::encode($state, $expires);
            if ($next === null || $this->swap($row, $raw, $next)) {
                return;
            }
        }
    }

    /**
 * Rows of abandoned units and locks of this prefix whose time is over: at most SWEEP_LIMIT, oldest first, by the
 * one process in an hour that takes the sweep's own row.
 */
    private function sweep() {
        if (!empty(self::$swept[$this->prefix])) {
            return;
        }
        self::$swept[$this->prefix] = true;
        $token = $this->take('_forge_ai_retry_' . $this->prefix . '_sweep', self::SWEEP_EVERY);
        if (!is_string($token) || $token === '') {
            return;
        }
        global $wpdb;
        $now   = sprintf('%010d', time());
        $names = $wpdb->get_col($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the layer's own rows, bounded
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %s ORDER BY option_id LIMIT %d",
            $wpdb->esc_like('_forge_ai_retry_' . $this->prefix . '_') . '%',
            $now,
            self::SWEEP_LIMIT
        ));
        $names = is_array($names) ? array_slice(array_values(array_filter($names, 'is_string')), 0, self::SWEEP_LIMIT) : [];
        if (!$names) {
            return;
        }
        $in = implode(', ', array_fill(0, count($names), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per name; the expiry is checked again
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name IN ($in) AND option_value < %s", array_merge($names, [$now])));
    }

    /**
 * Take a row that holds for $ttl seconds: create it, or overtake it when its time is over.
 *
 * @return string|false|null The token; false while it holds; null when it changed under us (try again); '' when
 * the database refused the write.
 */
    private function take($row, $ttl) {
        $now   = time();
        $token = bin2hex(random_bytes(16));
        $value = self::encode(['lock' => 1, 'token' => $token, 'created' => $now, 'rev' => self::rev()], $now + $ttl);
        $in    = $this->insert($row, $value);
        if ($in === null) {
            return '';
        }
        if ($in) {
            return $token;
        }
        $raw = $this->read($row);
        if ($raw === null) {
            return null;
        }
        $cur = self::decode($raw);
        if ($cur !== null && $cur['expires'] > $now) {
            return false;
        }
        return $this->swap($row, $raw, $value) ? $token : null;
    }

    /* ── Rows ─────────────────────────────────────────── */

    private static function db() {
        global $wpdb;
        return is_object($wpdb) && !empty($wpdb->options);
    }

    private function read($row) {
        global $wpdb;
        $v = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $row)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read past every cache on purpose
        return is_string($v) ? $v : null;
    }

    /**
 * INSERT IGNORE: true only for the one process whose row went in; false when the name is taken (0 rows, no error);
 * null when the database refused the statement (read-only, max_allowed_packet): IGNORE turns a duplicate into 0
 * rows, not those, and wpdb then answers false and says why in last_error.
 */
    private function insert($row, $value) {
        global $wpdb;
        $n = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $row, $value)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the atomic step; add_option is an upsert
        if ($n === false || (isset($wpdb->last_error) && (string) $wpdb->last_error !== '')) {
            return null;
        }
        return 1 === (int) $n;
    }

    /** Compare-and-set: true only when the row still held $old. */
    private function swap($row, $old, $new) {
        global $wpdb;
        return 1 === (int) $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new, $row, $old)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-set
    }

    /** Compare-and-delete: true only when the row still held $old. */
    private function drop($row, $old) {
        global $wpdb;
        return 1 === (int) $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $row, $old)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-delete
    }

    /** The figures as they come back from storage (JSON), so the first request and its repeat send the same body. */
    private static function snapshot(array $payload) {
        $json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
        $back = is_string($json) ? json_decode($json, true) : null;
        return is_array($back) ? $back : null;
    }

    /** ASCII only (JSON escapes the rest), so the database stores and compares exactly these bytes. */
    private static function encode(array $state, $expires) {
        $json = json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE);
        return is_string($json) ? sprintf('%010d', max(0, (int) $expires)) . '|' . $json : null;
    }

    /** @return array{expires:int,state:array}|null */
    private static function decode($raw) {
        if (!is_string($raw) || !preg_match('/^[0-9]{10}\|/', $raw)) {
            return null;
        }
        $state = json_decode(substr($raw, 11), true);
        return is_array($state) ? ['expires' => (int) substr($raw, 0, 10), 'state' => $state] : null;
    }

    private static function is_unit($state) {
        return is_array($state) && !empty($state['token']) && is_string($state['token'])
            && isset($state['payload']) && is_array($state['payload']) && isset($state['created']);
    }

    private static function rev() {
        return bin2hex(random_bytes(8));
    }
}

}
