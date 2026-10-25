<?php
if (!defined('ABSPATH')) exit;

class LANGFORGE_AI_Budget_Gate {

    /** The code of the error a refused request comes back as. */
    const DENIED = 'langforge_ai_over_budget';

    const MODEL_MULTIPLIERS = ['openai-mini' => 1, 'openai-gpt4' => 5];

    const SURCHARGE_TOKENS = 10000;

    const OUTPUT_TOKENS_MAX = 4096;

    /** Names of the parts of a run, as the caller is told which of them were left untranslated. */
    const PART_TITLE      = 'title';
    const PART_CONTENT    = 'content';
    const PART_EXCERPT    = 'excerpt';
    const PART_FIELDS     = 'custom_fields';
    const PART_FF_FIELDS  = 'field_forge_fields';
    const PART_VARIATIONS = 'variation_descriptions';
    const PART_SEO_TITLE  = 'seo_title';
    const PART_SEO_DESC   = 'seo_description';

    /** @var object The AI client. */
    private $ai;
    /** @var int The most the run may spend (credits). */
    private $max;
    /** @var int The table price of one request (credits, at least 1). */
    private $price;
    /** @var array|null The count of the client before the run (null: it keeps none). */
    private $before;
    /** @var int What the requests let through cost by the work-out above (the count of a client that keeps none). */
    private $sent = 0;
    /** @var string The part the run is on. */
    private $part = '';
    /** @var bool */
    private $stopped = false;
    /** @var string The parts that had a request refused, in the order they were first refused. */
    private $untranslated = [];

    /**
 * @param object $ai The AI client (translate, translate_bulk, and credits_report when it counts).
 * @param int $max The budget in credits.
 * @param int $price The table price of one request.
 * @param array|null $before credits_report of the client before the run.
 */
    public function __construct($ai, $max, $price, $before) {
        $this->ai     = $ai;
        $this->max    = max(0, (int) $max);
        $this->price  = max(1, (int) $price);
        $this->before = is_array($before) ? $before : null;
    }

    /** Whether $result is the error of a refused request. */
    public static function is_denial($result) {
        return is_wp_error($result) && $result->get_error_code() === self::DENIED;
    }

    /** The run begins a part: a request refused from here on is a request of this part. */
    public function begin($part) {
        $this->part = (string) $part;
    }

    /** Whether a request was refused. */
    public function stopped() {
        return $this->stopped;
    }

    /** @return string The parts that had a request refused (some of them may be translated in part). */
    public function untranslated() {
        return $this->untranslated;
    }

    /** What the run has spent so far, as far as it is known (credits). */
    public function spent() {
        $now = $this->before !== null && method_exists($this->ai, 'credits_report') ? $this->ai->credits_report() : null;
        if (!is_array($now)) {
            return $this->sent;
        }
        $charged   = max(0, (int) ($now['charged'] ?? 0) - (int) ($this->before['charged'] ?? 0));
        $uncounted = max(0, (int) ($now['uncounted'] ?? 0) - (int) ($this->before['uncounted'] ?? 0));
        // A call whose price no answer gave is counted at the least it can have cost: the table price times the model.
        return $charged + $uncounted * $this->price * $this->model_multiplier();
    }

    /** The model of the client (the parts cache keeps an answer under it). */
    public function current_model() {
        return method_exists($this->ai, 'current_model') ? $this->ai->current_model() : '';
    }

    /** The count of the client, as it is. */
    public function credits_report() {
        return method_exists($this->ai, 'credits_report') ? $this->ai->credits_report() : null;
    }

    /** Same as LANGFORGE_AI_Client::translate: one request, or the error DENIED. */
    public function translate($text, $source_lang, $target_lang, $context = '') {
        if (trim((string) $text) === '') {
            // Nothing goes out for an empty text.
            return $this->ai->translate($text, $source_lang, $target_lang, $context);
        }
        $cost    = $this->price_of($text);
        $refused = $this->check($cost);
        if ($refused !== null) {
            return $refused;
        }
        $this->sent += $cost;
        return $this->ai->translate($text, $source_lang, $target_lang, $context);
    }

    /**
 * Same as LANGFORGE_AI_Client::translate_bulk (which asks one segment after the other): the segments go one at a
 * time, each after its check, and the answer holds the segments that were translated before the stop.
 */
    public function translate_bulk($segments, $source_lang, $target_lang, $force = false) {
        $answers = [];
        foreach ((array) $segments as $segment) {
            $cost    = $this->price_of(isset($segment['text']) ? $segment['text'] : '');
            $refused = $this->check($cost);
            if ($refused !== null) {
                break;
            }
            $this->sent += $cost;
            $one = $this->ai->translate_bulk([$segment], $source_lang, $target_lang, $force);
            if (is_wp_error($one)) {
                // credits_exhausted is a hard stop for the caller, as it is for the client itself.
                return $one;
            }
            if (is_array($one)) {
                $answers = array_merge($answers, $one);
            }
        }
        return $answers;
    }

    /** The multiplier of the model of the client (1 for a model the table does not know). */
    private function model_multiplier() {
        return self::multiplier_of(method_exists($this->ai, 'current_model') ? (string) $this->ai->current_model() : '');
    }

    /** The multiplier of a translation model (1 for a model the table does not know). */
    public static function multiplier_of($model) {
        $model = (string) $model;
        return isset(self::MODEL_MULTIPLIERS[$model]) ? self::MODEL_MULTIPLIERS[$model] : 1;
    }

    /**
 * What the service will charge for a request with this text: the table price, times the multiplier of the model, times
 * ceil(tokens / 10 000) (at least 1). The tokens are the ones the service counts, prompt and answer: the text at three
 * bytes a token (more than the usual four, so that the estimate is not under) and an answer as long as the text, at most
 * OUTPUT_TOKENS_MAX.
 *
 * Public and static: the estimate of a translation is made before the call with the same figures (the MCP tool adds up the
 * requests of the title, of every part of the body and of the excerpt).
 *
 * @param string $text The text of the request.
 * @param int $price The table price of one request.
 * @param string $model The translation model ('' or unknown: 1x).
 */
    public static function request_price($text, $price, $model) {
        $in     = (int) ceil(strlen((string) $text) / 3);
        $tokens = $in + min($in, self::OUTPUT_TOKENS_MAX);
        $steps  = max(1, (int) ceil($tokens / self::SURCHARGE_TOKENS));
        return max(1, (int) $price) * self::multiplier_of($model) * $steps;
    }

    private function price_of($text) {
        return self::request_price($text, $this->price, method_exists($this->ai, 'current_model') ? (string) $this->ai->current_model() : '');
    }

    /** The error for a request that costs $cost and does not fit (null: it fits). */
    private function check($cost) {
        $spent = $this->spent();
        if (!$this->stopped && $spent + $cost <= $this->max) {
            return null;
        }
        $this->stopped = true;
        if ($this->part !== '' && !in_array($this->part, $this->untranslated, true)) {
            $this->untranslated[] = $this->part;
        }
        return new WP_Error(self::DENIED, sprintf(
            'The next request would go over the budget of %1$d credits (%2$d spent, a request costs %3$d): it was not sent.',
            $this->max,
            $spent,
            $cost
        ), ['part' => $this->part, 'spent' => $spent, 'max_credits' => $this->max]);
    }
}
