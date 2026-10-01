<?php
/**
 * LangForge Pro Bridge — extension API for the Pro add-on.
 *
 * The Free plugin owns this contract. The Pro add-on (langforge-pro)
 * `register_feature`s every Pro feature it ships and `enable_feature`s
 * those covered by its own licence. The core asks nothing about licensing
 * (wp.org Guideline 5, since 1.0.40): only whether the add-on is loaded and
 * new enough (addon_active) and which of its features it reports running
 * (is_enabled).
 *
 * See SPLIT_PLAN.md §5.3 for the full Free/Pro split contract.
 *
 * @package LangForge
 * @since 2.0.0
 */

if (!defined('ABSPATH')) exit;

class LANGFORGE_Pro_Bridge {

    /** @var LANGFORGE_Pro_Bridge|null */
    private static $instance = null;

    /** @var array<string, array> Pro-feature slug => metadata. */
    private $features = [];

    /** @var array<string, bool> Pro-feature slug => enabled flag. */
    private $enabled = [];

    public static function instance(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    /**
 * Is a given Pro add-on version new enough for this core?
 *
 * Pure on purpose — the two versions come in as strings, so the rule can
 * be tested without a site and the caller decides where they came from.
 *
 * @param string $pro_version Installed add-on version, '' when no add-on.
 * @param string $min_pro Oldest add-on this core works with, '' to skip.
 * @return string 'absent' | 'outdated' | 'ok'
 */
    public static function pro_version_status(string $pro_version, string $min_pro): string {
        if ($pro_version === '') {
            return 'absent';
        }
        if ($min_pro === '') {
            return 'ok';
        }
        return version_compare($pro_version, $min_pro, '<') ? 'outdated' : 'ok';
    }

    /**
 * The same question about the site this is running on.
 *
 * LANGFORGE_Pro_Loader is declared only by the add-on, so its absence is the
 * authoritative "no Pro here" — a stale LANGFORGE_PRO_VERSION left behind in a
 * half-deleted file cannot fake an install.
 */
    public static function installed_pro_status(): string {
        if (!class_exists('LANGFORGE_Pro_Loader')) {
            return 'absent';
        }
        return self::pro_version_status(
            defined('LANGFORGE_PRO_VERSION') ? (string) LANGFORGE_PRO_VERSION : '0',
            defined('LANGFORGE_MIN_PRO') ? (string) LANGFORGE_MIN_PRO : ''
        );
    }

    /**
 * Is the add-on on this site too old to be believed?
 *
 * True for exactly one of the three states. 'absent' is not something to
 * act on — there is nothing installed to disbelieve, and class_exists
 * already answers it everywhere else — and 'ok' is the normal case.
 *
 * WHAT THE FREE SIDE DOES WITH A STALE ADD-ON, and why: it reports its
 * features as ABSENT, not as present-but-warned-about.
 *
 * "Warn and carry on" leaves a feature that is present and lies. An add-on
 * that predates the contract it is being asked to honour is not working
 * code for that contract; it is code that answers the wrong question
 * confidently. Here that matters most where the feature
 * acts on its own: bulk AI translation walks the whole library, spends
 * credits per string and writes translations, without being asked again
 * between one post and the next.
 *
 * Carrying on also inverts the product's own arithmetic: a CURRENT add-on
 * whose licence lapsed is switched off, and a STALE one is left running,
 * because the stale one is precisely the one that cannot be asked. The
 * more out of date it is, the more of the product it gets.
 *
 * Absent is the right shape because it is a state every screen and every
 * caller here already renders correctly (Guideline 5 — availability means
 * working code is on disk), and one the operator leaves by pressing
 * Update. Nothing already stored is touched and the settings the add-on
 * wrote are kept.
 *
 * The whole add-on is taken, not a subset of its features: nothing in this
 * repository maps a feature slug to the add-on release that introduced its
 * half of the contract, so there is no honest way to say which of them an
 * older add-on still holds.
 */
    public static function pro_addon_is_too_old(): bool {
        return self::installed_pro_status() === 'outdated';
    }

    /** Whether Lang Forge Pro is loaded and new enough for this core — all the core knows about it. */
    public static function addon_active(): bool {
        return self::installed_pro_status() === 'ok';
    }

    /**
 * An add-on older than LANGFORGE_MIN_PRO reaches for the licence class
 * this core no longer carries (it moved into the add-on with Pro 1.1.4)
 * and would fatal on boot, so its plugins_loaded callbacks are removed
 * before they run; the outdated notice asks for an update. Callbacks that
 * already ran are untouched, and named callbacks are not closures — the
 * update client of Pro 1.1.4 and later registers at priority 1 by name
 * for exactly that reason.
 */
    public static function keep_outdated_addon_from_booting(): void {
        global $wp_filter;
        if (!self::pro_addon_is_too_old() || !defined('LANGFORGE_PRO_DIR') || !isset($wp_filter['plugins_loaded'])) {
            return;
        }
        $addon_dir = wp_normalize_path((string) LANGFORGE_PRO_DIR);
        foreach ($wp_filter['plugins_loaded']->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                if (!($callback['function'] instanceof Closure)) {
                    continue;
                }
                $file = wp_normalize_path((string) (new ReflectionFunction($callback['function']))->getFileName());
                if (strpos($file, $addon_dir) === 0) {
                    remove_action('plugins_loaded', $callback['function'], $priority);
                }
            }
        }
    }

    /**
 * Register that a Pro feature exists in this site's Pro add-on.
 * Idempotent — calling twice with the same slug overwrites metadata.
 */
    public function register_feature(string $slug, array $meta = []): void {
        $this->features[$slug] = $meta;
    }

    /** Is this Pro feature shipped by the currently-installed Pro add-on? */
    public function has_feature(string $slug): bool {
        return isset($this->features[$slug]);
    }

    /** Mark a Pro feature as enabled for this environment (license check passed). */
    public function enable_feature(string $slug): void {
        $this->enabled[$slug] = true;
    }

    /** Mark a Pro feature as disabled (license downgraded, trial expired, ...). */
    public function disable_feature(string $slug): void {
        unset($this->enabled[$slug]);
    }

    /**
 * True only when the feature is BOTH registered by Pro AND currently enabled.
 * Free callsites should always use this — it returns false on Free-only
 * sites because Pro never registers anything.
 */
    public function is_enabled(string $slug): bool {
        // …and false on a site whose add-on is too old for this core, whatever
        // that add-on registered and enabled: this is the one chokepoint every
        // free callsite reaches, so a stale add-on is reported absent here
        // rather than at each caller.
        if (self::pro_addon_is_too_old()) {
            return false;
        }
        return !empty($this->enabled[$slug]);
    }

    /**
 * Full feature registry — for admin UI listing.
 * Returns a list of arrays merged from registered metadata plus slug + enabled flag.
 */
    public function all_features(): array {
        $out = [];
        foreach ($this->features as $slug => $meta) {
            $out[] = array_merge(
                ['slug' => $slug, 'enabled' => $this->is_enabled($slug)],
                $meta
            );
        }
        return $out;
    }

    /** Free-core version — Pro reads this to gate by compatibility. */
    public function core_version(): string {
        return defined('LANGFORGE_VERSION') ? LANGFORGE_VERSION : '0.0.0';
    }
}
