<?php
declare(strict_types=1);

namespace SlateModules\LastLeader;

use Slate\App;
use Slate\ContentModel;
use Slate\Media;
use Slate\Posts;
use Slate\Terms;

/**
 * Last Leader data layer: URL context, leader collections and ordering rules.
 * Everything is computed from content on demand (cached per request; the page cache keeps pages fast).
 */
final class LL
{
    public const NAT_DEFAULT = 'us';
    public const AGE = 80;

    /** Page number of the current request (from /2/, /page/2/). */
    public static int $page = 1;
    /** Country slug that role links point into (current URL's country, or the loop's country). */
    public static ?string $natCtx = null;

    private static ?array $leaders = null;
    private static ?array $natBySlug = null;
    private static array $lastPager = [];

    // ------------------------------------------------------------------ countries & roles

    public static function nations(): array
    {
        if (self::$natBySlug === null) {
            self::$natBySlug = [];
            foreach (Terms::all('nationality') as $t) {
                self::$natBySlug[$t['slug']] = $t;
            }
        }
        return self::$natBySlug;
    }

    public static function validNat(string $slug): bool
    {
        return isset(self::nations()[$slug]);
    }

    /** Country of the current URL ("/in/…"), or null. */
    public static function urlNat(): ?string
    {
        $seg = explode('/', trim(App::path(), '/'))[0] ?? '';
        return $seg !== '' && self::validNat($seg) ? $seg : null;
    }

    public static function ctxNat(): string
    {
        return self::$natCtx ?? self::urlNat() ?? self::NAT_DEFAULT;
    }

    /** Countries a role is enabled for ("Enable Role for Countries"); empty = all. */
    public static function roleCountries(array $role): array
    {
        $byId = [];
        foreach (self::nations() as $slug => $t) {
            $byId[(int)$t['id']] = $slug;
        }
        $out = [];
        foreach ((array)($role['fields']['select_countries'] ?? []) as $id) {
            if (isset($byId[(int)$id])) {
                $out[] = $byId[(int)$id];
            }
        }
        return array_values(array_unique($out));
    }

    public static function roleNat(array $role, ?string $ctx = null): string
    {
        $ctx ??= self::ctxNat();
        $allowed = self::roleCountries($role);
        if (!$allowed) {
            return self::validNat($ctx) ? $ctx : self::NAT_DEFAULT;
        }
        return in_array($ctx, $allowed, true) ? $ctx : $allowed[0];
    }

    public static function roleAllowed(array $role, string $nat): bool
    {
        $allowed = self::roleCountries($role);
        return $allowed ? in_array($nat, $allowed, true) : self::validNat($nat);
    }

    // ------------------------------------------------------------------ leaders

    /** All published leaders with their terms (one query per request). */
    public static function leaders(): array
    {
        if (self::$leaders === null) {
            // Posts::query caps a page at 500 rows, so read every page.
            self::$leaders = [];
            for ($page = 1; $page <= 100; $page++) {
                $items = Posts::query(['type' => 'leaders', 'status' => 'publish', 'limit' => 500, 'page' => $page, 'count' => false, 'with_terms' => true,
                    'orderby' => 'published_at', 'order' => 'DESC'])['items'];
                foreach ($items as $p) {
                    self::$leaders[(int)$p['id']] = $p;
                }
                if (count($items) < 500) {
                    break;
                }
            }
            Media::prime(array_filter(array_map(static fn($p) => (int)$p['featured_media_id'], self::$leaders)));
        }
        return self::$leaders;
    }

    public static function hasTerm(array $post, string $tax, int $termId): bool
    {
        foreach ($post['terms'][$tax] ?? [] as $t) {
            if ((int)$t['id'] === $termId) {
                return true;
            }
        }
        return false;
    }

    public static function termsOf(array $post, string $tax): array
    {
        if (!isset($post['terms'])) {
            $post['terms'] = Terms::forPosts([(int)$post['id']])[(int)$post['id']] ?? [];
        }
        return $post['terms'][$tax] ?? [];
    }

    /** Deceased, or 80 or older today: listed after everyone else. */
    public static function demoted(array $p): bool
    {
        if (!empty($p['fields']['death_date'])) {
            return true;
        }
        $b = (string)($p['fields']['birth_date'] ?? '');
        $ts = $b !== '' ? strtotime($b . ' +' . self::AGE . ' years') : false;
        return $ts !== false && $ts <= time();
    }

    /** menu_order ASC, newest first (WordPress loops "menu_order + date"). */
    public static function byMenuDate(array $list): array
    {
        // Ties (same order and publish time) keep creation order.
        usort($list, static fn($a, $b) => [(int)$a['menu_order'], strtotime((string)$b['published_at']), (int)$a['id']]
            <=> [(int)$b['menu_order'], strtotime((string)$a['published_at']), (int)$b['id']]);
        return $list;
    }

    /** Selected first (in their order), then active before demoted, then A–Z. */
    public static function tiered(array $list, array $selected = []): array
    {
        $pos = array_flip(array_map('intval', $selected));
        usort($list, static function ($a, $b) use ($pos) {
            $ka = [isset($pos[(int)$a['id']]) ? 0 : 1, $pos[(int)$a['id']] ?? 0, self::demoted($a) ? 1 : 0, mb_strtolower((string)$a['title'])];
            $kb = [isset($pos[(int)$b['id']]) ? 0 : 1, $pos[(int)$b['id']] ?? 0, self::demoted($b) ? 1 : 0, mb_strtolower((string)$b['title'])];
            return $ka <=> $kb;
        });
        return $list;
    }

    /** A term and all its descendants (archives include child terms, like WordPress). */
    public static function withChildren(array $term): array
    {
        $ids = [(int)$term['id']];
        $all = Terms::all($term['taxonomy']);
        for ($i = 0; $i < count($ids) && $i < 500; $i++) {
            foreach ($all as $t) {
                if ((int)($t['parent_id'] ?? 0) === $ids[$i] && !in_array((int)$t['id'], $ids, true)) {
                    $ids[] = (int)$t['id'];
                }
            }
        }
        return $ids;
    }

    /** Leaders of an archive term; role archives are scoped to the URL's country. */
    public static function termLeaders(array $term, bool $children = true): array
    {
        $nat = $term['taxonomy'] === 'role' ? (self::nations()[self::urlNat() ?? ''] ?? null) : null;
        $ids = $children ? self::withChildren($term) : [(int)$term['id']];
        return array_values(array_filter(self::leaders(), static fn($p) => array_intersect($ids, array_map(static fn($t) => (int)$t['id'], $p['terms'][$term['taxonomy']] ?? []))
            && (!$nat || self::hasTerm($p, 'nationality', (int)$nat['id']))));
    }

    /**
     * Leader collections used by the templates.
     *   similar        leaders sharing a role with the current one (with a photo)
     *   term_featured  up to 4 of the archive term, featured first
     *   term           every leader of the archive term, tiered, paginated
     *   kp             keyword-page feed: selected leaders, then those matching the page's country/role/location
     *   wall|featured  homepage placement flags
     *   recent         newest leaders with a photo
     *   country_faces  7 faces of the loop's country
     */
    public static function collection(string $source, array $ctx, array $args): array
    {
        $post = $ctx['post'] ?? null;
        $term = $ctx['ll_term'] ?? $ctx['term'] ?? null;
        $photo = static fn($p) => !empty($p['featured_media_id']);
        $all = self::leaders();
        switch ($source) {
            case 'similar':
                // Same country as the current leader, sharing at least one role.
                $roles = array_map(static fn($t) => (int)$t['id'], self::termsOf($post ?? [], 'role'));
                $nat = self::nat($post ?? []);
                $list = array_filter($all, static fn($p) => (int)$p['id'] !== (int)($post['id'] ?? 0) && $photo($p)
                    && (!$nat || self::hasTerm($p, 'nationality', (int)$nat['id']))
                    && array_intersect($roles, array_map(static fn($t) => (int)$t['id'], $p['terms']['role'] ?? [])));
                return self::byMenuDate(array_values($list));
            case 'term_featured':
                if (!$term) {
                    return [];
                }
                $list = array_filter(self::termLeaders($term, false), $photo);
                usort($list, static fn($a, $b) => [empty($a['fields']['ll_featured']) ? 1 : 0, (int)$a['menu_order'], strtotime((string)$b['published_at'])]
                    <=> [empty($b['fields']['ll_featured']) ? 1 : 0, (int)$b['menu_order'], strtotime((string)$a['published_at'])]);
                return array_values($list);
            case 'term_all':
                // Archive grid: featured leaders of this term first, then everyone else (active before 80+/deceased, A to Z).
                // Honours the visitor's filters (?gender=&age=&status=&role=) when the block has filters=1.
                if (!$term) {
                    return [];
                }
                $list = self::termLeaders($term);
                if (!empty($args['filters'])) {
                    $list = self::applyFilters($list, self::filterArgs());
                }
                $feat = array_values(array_filter($list, static fn($p) => !empty($p['fields']['ll_featured'])));
                $rest = array_values(array_filter($list, static fn($p) => empty($p['fields']['ll_featured'])));
                return array_merge(self::byMenuDate($feat), self::tiered($rest));
            case 'term':
                return $term ? self::tiered(self::termLeaders($term)) : [];
            case 'kp':
                return $post ? self::keywordFeed($post) : [];
            case 'wall':
            case 'featured':
                $flag = 'll_' . $source;
                return self::byMenuDate(array_values(array_filter($all, static fn($p) => $photo($p) && !empty($p['fields'][$flag]))));
            case 'recent':
                $list = array_values(array_filter($all, $photo));
                usort($list, static fn($a, $b) => [strtotime((string)$b['published_at']), (int)$a['id']] <=> [strtotime((string)$a['published_at']), (int)$b['id']]);
                return $list;
            case 'latest':
                $list = array_values($all);
                usort($list, static fn($a, $b) => [strtotime((string)$b['published_at']), (int)$a['id']] <=> [strtotime((string)$a['published_at']), (int)$b['id']]);
                return $list;
            case 'country_faces':
                if (!$term) {
                    return [];
                }
                return self::byMenuDate(array_values(array_filter($all, static fn($p) => $photo($p) && self::hasTerm($p, 'nationality', (int)$term['id']))));
            case 'ids':
                $ids = array_map('intval', explode(',', (string)($args['ids'] ?? '')));
                return array_values(array_filter(array_map(static fn($id) => $all[$id] ?? null, $ids)));
        }
        return [];
    }

    // ------------------------------------------------------------------ archive filters

    /** Age buckets for the archive filter (living leaders only). */
    public const AGE_BUCKETS = ['u40' => ['Under 40', 0, 39], '40-59' => ['40 to 59', 40, 59], '60-79' => ['60 to 79', 60, 79], '80p' => ['80 and over', 80, 200]];

    /** The visitor's archive filters from the query string, validated. */
    public static function filterArgs(): array
    {
        $out = [];
        $g = $_GET['gender'] ?? '';
        if (is_string($g) && preg_match('/^[a-z0-9-]{1,60}$/', $g)) {
            $out['gender'] = $g;
        }
        $a = $_GET['age'] ?? '';
        if (is_string($a) && isset(self::AGE_BUCKETS[$a])) {
            $out['age'] = $a;
        }
        $s = $_GET['status'] ?? '';
        if ($s === 'living' || $s === 'deceased') {
            $out['status'] = $s;
        }
        $r = $_GET['role'] ?? '';
        if (is_string($r) && preg_match('/^[a-z0-9-]{1,80}$/', $r)) {
            $out['role'] = $r;
        }
        return $out;
    }

    public static function deceased(array $p): bool
    {
        return !empty($p['fields']['death_date']);
    }

    /** Age today of a living leader (birth date, or the birth-year term), else null. */
    public static function ageOf(array $p): ?int
    {
        if (self::deceased($p)) {
            return null;
        }
        $b = (string)($p['fields']['birth_date'] ?? '');
        if ($b !== '' && ($ts = strtotime($b)) !== false) {
            $born = new \DateTimeImmutable('@' . $ts);
            return (int)$born->diff(new \DateTimeImmutable('now'))->y;
        }
        $y = (int)(self::termsOf($p, 'birth-year')[0]['name'] ?? 0);
        return $y > 1000 ? (int)date('Y') - $y : null;
    }

    public static function termSlugs(array $p, string $tax): array
    {
        return array_map(static fn($t) => (string)$t['slug'], $p['terms'][$tax] ?? []);
    }

    /** Leaders matching every filter, except the group named in $skip (used for option counts). */
    public static function applyFilters(array $list, array $f, string $skip = ''): array
    {
        return array_values(array_filter($list, static function ($p) use ($f, $skip) {
            if (isset($f['gender']) && $skip !== 'gender' && !in_array($f['gender'], self::termSlugs($p, 'gender'), true)) {
                return false;
            }
            if (isset($f['role']) && $skip !== 'role' && !in_array($f['role'], self::termSlugs($p, 'role'), true)) {
                return false;
            }
            if (isset($f['status']) && $skip !== 'status' && self::deceased($p) !== ($f['status'] === 'deceased')) {
                return false;
            }
            if (isset($f['age']) && $skip !== 'age') {
                $age = self::ageOf($p);
                [, $lo, $hi] = self::AGE_BUCKETS[$f['age']];
                if ($age === null || $age < $lo || $age > $hi) {
                    return false;
                }
            }
            return true;
        }));
    }

    /** URL path of the current archive (role archives keep the URL's country). */
    public static function archiveBase(array $ctx): string
    {
        $term = $ctx['term'] ?? null;
        if (!$term) {
            return (string)parse_url(Posts::permalink($ctx['post'] ?? ['type' => 'page', 'slug' => '', 'id' => 0]), PHP_URL_PATH);
        }
        if ($term['taxonomy'] === 'role' && ($nat = self::urlNat())) {
            return url($nat . '/role/' . $term['slug'] . '/');
        }
        return (string)parse_url(Terms::link($term), PHP_URL_PATH);
    }

    public static function keywordFeed(array $page): array
    {
        $sel = array_values(array_unique(array_map('intval', (array)($page['fields']['select_leaders'] ?? []))));
        $all = self::leaders();
        if (!empty($page['fields']['show_only_selected_leaders'])) {
            $list = array_values(array_filter(array_map(static fn($id) => $all[$id] ?? null, $sel)));
            return self::tiered($list, $sel);
        }
        $groups = [];
        foreach (['nationality', 'role', 'location'] as $tax) {
            $ids = array_map(static fn($t) => (int)$t['id'], self::termsOf($page, $tax));
            if ($ids) {
                $groups[$tax] = $ids;
            }
        }
        $list = array_filter($all, static function ($p) use ($groups, $sel) {
            if (in_array((int)$p['id'], $sel, true)) {
                return true;
            }
            if (!$groups) {
                return !$sel;
            }
            foreach ($groups as $tax => $ids) {
                if (!array_intersect($ids, array_map(static fn($t) => (int)$t['id'], $p['terms'][$tax] ?? []))) {
                    return false;
                }
            }
            return true;
        });
        return self::tiered(array_values($list), $sel);
    }

    /** Slice for the current page; remembers counts for {{{ll:pager}}}. */
    public static function paginate(array $list, int $per, string $base, ?int $page = null, string $param = ''): array
    {
        $per = max(1, $per);
        $pages = max(1, (int)ceil(count($list) / $per));
        $page = min(max(1, $page ?? self::$page), $pages);
        self::$lastPager = ['page' => $page, 'pages' => $pages, 'base' => $base, 'total' => count($list), 'param' => $param];
        return array_slice($list, ($page - 1) * $per, $per);
    }

    public static function pager(): array
    {
        return self::$lastPager;
    }

    // ------------------------------------------------------------------ per-leader labels (were cached post meta on WordPress)

    public static function nat(array $p): ?array
    {
        return self::termsOf($p, 'nationality')[0] ?? null;
    }

    public static function natTerm(array $p): ?array
    {
        $n = self::nat($p);
        return $n ? (self::nations()[$n['slug']] ?? $n) : null;
    }

    public static function date(?string $ymd): string
    {
        $ts = $ymd ? strtotime($ymd) : false;
        return $ts ? date('F j, Y', $ts) : '';
    }

    public static function counts(): array
    {
        static $c = null;
        if ($c === null) {
            $c = [];
            foreach (self::leaders() as $p) {
                foreach (['role', 'nationality'] as $tax) {
                    foreach ($p['terms'][$tax] ?? [] as $t) {
                        $c[(int)$t['id']] = ($c[(int)$t['id']] ?? 0) + 1;
                    }
                }
            }
        }
        return $c;
    }

    /** Roles with leaders in a country, most used first (then A–Z): [[role, count], …] */
    public static function countryRoles(array $nat): array
    {
        $n = [];
        $byId = [];
        foreach (self::leaders() as $p) {
            if (!self::hasTerm($p, 'nationality', (int)$nat['id'])) {
                continue;
            }
            foreach ($p['terms']['role'] ?? [] as $r) {
                $n[(int)$r['id']] = ($n[(int)$r['id']] ?? 0) + 1;
                $byId[(int)$r['id']] = $r;
            }
        }
        $rows = array_map(static fn($id) => [$byId[$id], $n[$id]], array_keys($n));
        usort($rows, static fn($a, $b) => [-$a[1], mb_strtolower($a[0]['name'])] <=> [-$b[1], mb_strtolower($b[0]['name'])]);
        return $rows;
    }

    public static function slug(string $s): string
    {
        // WordPress sanitize_title(): "&" and other punctuation disappear, spaces become dashes.
        $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8');
        $s = mb_strtolower(strip_tags($s));
        $s = preg_replace('/&.+?;/', '', $s);
        $s = preg_replace('/[^a-z0-9 _-]/u', '', (string)$s);
        $s = preg_replace('/\s+/', '-', trim((string)$s));
        return trim((string)preg_replace('/-+/', '-', (string)$s), '-');
    }

    public static function typeOk(string $t): bool
    {
        return ContentModel::type($t) !== null;
    }
}
