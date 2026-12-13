<?php
/**
 * Last Leader site module: URLs, ordering rules and template tags used by the site's Templates.
 *
 * Tags (inside Templates):
 *   {{ll:nat_name}} {{{ll:flag}}} {{ll:nat_url}} {{ll:born}} {{ll:died}} {{ll:city}} {{ll:role_names}} {{{ll:photo:css-class}}}
 *   {{{ll:toc}}} {{{ll:biography}}} {{{ll:awards}}} {{{ll:videos}}} {{{ll:faqs}}} {{{ll:sources}}} {{{ll:highlights}}}
 *   {{{ll:filter_box}}} (archive filters: gender, age, status, role; GET ?gender=&age=&status=&role=)
 *   {{ll:count_label}} {{ll:count_num}} {{{ll:roles_html}}} {{{ll:pager}}} {{{ll:term_flag}}}
 * Blocks:
 *   {{#ll_leaders source=similar|term_featured|term_all|term|kp|wall|featured|recent|country_faces limit=4 per=12}} … {{else}} … {{/ll_leaders}}
 *   {{#ll_attached type=books limit=12}} … {{/ll_attached}}    {{#ll_posts limit=4}} … {{/ll_posts}} (related reading)
 *   {{#ll_countries}} … {{/ll_countries}}   {{#ll_country_roles from=0 limit=20}} … {{/ll_country_roles}}   {{#ll_roles}} … {{/ll_roles}}
 *   {{#if ll:has_videos}} etc. for has_videos, has_awards, has_attached, has_faqs, has_sources, has_bio, died
 */
declare(strict_types=1);

use Slate\App;
use Slate\Frontend;
use Slate\Hooks;
use Slate\Media;
use Slate\Options;
use Slate\Posts;
use Slate\Sanitizer;
use Slate\Terms;
use SlateModules\LastLeader\LL;

require_once __DIR__ . '/src/LL.php';

// ---------------------------------------------------------------- site templates (Templates in the dashboard)

/**
 * The site's page designs as Slate Templates. Installed once (activation); existing templates are left alone so
 * edits made in the dashboard are never overwritten. ll_install_templates(true) restores the originals.
 */
function ll_install_templates(bool $force = false): array
{
    $dir = __DIR__ . '/templates/';
    $plan = [
        ['single', 'leaders', 'single-leaders.html', 'Leader profile'],
        ['single', 'books', 'single-resource.html', 'Book'],
        ['single', 'events', 'single-resource.html', 'Event'],
        ['single', 'organizations', 'single-resource.html', 'Organization'],
        ['single', 'keyword-page', 'single-keyword-page.html', 'Keyword page (curated list)'],
        ['single', 'post', 'single-post.html', 'Blog post'],
        ['single', 'page__home', 'single-page-home.html', 'Homepage'],
        ['single', 'page__leaders', 'single-page-leaders.html', 'Leaders page'],
        ['archive', 'post', 'archive-post.html', 'Blog listing'],
        ['archive', 'books', 'archive-resource.html', 'Books listing'],
        ['archive', 'events', 'archive-resource.html', 'Events listing'],
        ['term', 'role', 'term-role.html', 'Role archive (per country)'],
        ['term', 'nationality', 'term-nationality.html', 'Country archive'],
        ['term', 'category', 'archive-post.html', 'Blog topic'],
        ['term', 'tag', 'archive-post.html', 'Blog tag'],
        ['special', '404', 'special-404.html', 'Page not found'],
    ];
    $existing = [];
    foreach (\Slate\Templates::all() as $t) {
        $existing[$t['kind'] . '/' . $t['target']] = $t;
    }
    $done = [];
    foreach ($plan as [$kind, $target, $file, $name]) {
        $cur = $existing["$kind/$target"] ?? null;
        if ($cur && !$force) {
            continue;
        }
        $html = str_replace('%TYPE%', $target, (string)file_get_contents($dir . $file));
        \Slate\Templates::save(['id' => $cur['id'] ?? 'll' . substr(md5("$kind/$target"), 0, 10), 'name' => $name, 'kind' => $kind, 'target' => $target,
            'html' => $html, 'css' => '', 'wrap' => true, 'enabled' => true]);
        $done[] = "$kind/$target";
    }
    return $done;
}
Hooks::add('module_activated_lastleader', static function (): void {
    ll_install_templates();
});

// ---------------------------------------------------------------- URLs

// Role archives live inside a country: /in/role/author/ (pagination /in/role/author/2/).
Hooks::add('taxonomies', static function (array $taxes): array {
    if (isset($taxes['role'])) {
        $taxes['role']['rewrite'] = '%nationality%/role';
    }
    return $taxes;
});

Hooks::add('route_path', static function (string $path): string {
    if (preg_match('#^(.*)/page/(\d+)$#', $path, $m)) {
        LL::$page = max(1, (int)$m[2]);
    }
    // /us/role/author/2 → page 2 of the role archive
    if (preg_match('#^/([a-z]{2,3})/role/([^/]+)/(\d+)$#', $path, $m)) {
        LL::$page = max(1, (int)$m[3]);
        return "/$m[1]/role/$m[2]/page/$m[3]";
    }
    // /us/page/sales-masters/2 → page 2 of a keyword page's leader feed
    if (preg_match('#^/([a-z]{2,3})/page/([^/]+)/(?:page/)?(\d+)$#', $path, $m) && !ctype_digit($m[2])) {
        LL::$page = max(1, (int)$m[3]);
        return "/$m[1]/page/$m[2]";
    }
    return $path;
});

Hooks::add('term_link', static function (string $path, array $term): string {
    if ($term['taxonomy'] === 'role') {
        return url(LL::roleNat($term) . '/role/' . $term['slug'] . '/');
    }
    return $path;
});

// A role opened in a country it is not enabled for is a 404 (as on the old site).
Hooks::add('init', static function (): void {
    if (preg_match('#^/([a-z]{2,3})/role/([^/]+)#', App::path(), $m) && LL::validNat($m[1])) {
        $role = Terms::findBySlug('role', $m[2]);
        if ($role && !LL::roleAllowed($role, $m[1])) {
            Frontend::notFound();
            exit;
        }
    }
}, 20);

// Brand logo: the imported header and footer print the site name as text (.ll-logo). When Settings › Logo is set,
// show that image instead, on every page; the link and its text stay for screen readers and search engines.
Hooks::add('head', static function (): void {
    $id = (int)Options::get('site_logo', 0);
    $m = $id ? Media::find($id) : null;
    if (!$m) {
        return;
    }
    $w = (int)($m['width'] ?? 0);
    $h = (int)($m['height'] ?? 0);
    $ratio = $w > 0 && $h > 0 ? $w / $h : 1.0;
    $head = (int)round(84 * $ratio);
    $foot = (int)round(110 * $ratio);
    echo '<style id="lastleader-logo">.slatekit .ll-logo{gap:0}.slatekit .ll-logo::before{content:none!important;display:none!important}'
        . '.slatekit .ll-logo a{display:block;width:' . $head . 'px;height:84px;background:url("' . e(Media::url($m)) . '") no-repeat left center/contain;'
        . 'font-size:0!important;line-height:0;color:transparent!important;overflow:hidden;text-decoration:none}'
        . '.slatekit-location-footer .ll-logo a{width:' . $foot . 'px;height:110px}</style>';
});

// ---------------------------------------------------------------- components (ports of the old shortcodes)

function ll_faq_html(array $rows): string
{
    static $js = false;
    $items = '';
    $schema = [];
    foreach ($rows as $r) {
        $q = trim((string)($r['question'] ?? ''));
        $a = (string)($r['answer'] ?? '');
        if ($q === '' || trim(strip_tags($a)) === '') {
            continue;
        }
        $items .= '<div class="acf-faq-item"><div class="acf-faq-question" role="button" aria-expanded="false" tabindex="0">' . e($q) . '</div><div class="acf-faq-answer">' . $a . '</div></div>';
        // Same text as the old site's schema: tags stripped, entities kept.
        $strip = static fn(string $h) => trim(strip_tags((string)preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $h)));
        $schema[] = ['@type' => 'Question', 'name' => $strip(e($q)), 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $strip($a)]];
    }
    if ($items === '') {
        return '';
    }
    $script = '';
    if (!$js) {
        $js = true;
        $script = '<script>document.addEventListener("click",function(e){var q=e.target.closest(".acf-faq-question");if(!q)return;var w=q.closest(".acf-faq-wrapper");if(!w)return;var a=q.nextElementSibling,o=q.classList.contains("active");w.querySelectorAll(".acf-faq-question.active").forEach(function(x){if(x!==q){x.classList.remove("active");x.setAttribute("aria-expanded","false");x.nextElementSibling.style.display="none"}});q.classList.toggle("active",!o);q.setAttribute("aria-expanded",!o);a.style.display=o?"none":"block"});document.addEventListener("keydown",function(e){if(e.key!=="Enter"&&e.key!==" ")return;var q=e.target.closest(".acf-faq-question");if(!q||!q.closest(".acf-faq-wrapper"))return;e.preventDefault();q.click()});</script>';
    }
    return '<h2>Frequently Asked Questions</h2><div class="acf-faq-wrapper">' . $items . '</div>' . $script
        . '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $schema], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . '</script>';
}

/** Posts of the blog listing, or of the archive's category / tag (newest first). */
function ll_archive_posts(array $ctx): array
{
    static $cache = [];
    $term = $ctx['term'] ?? null;
    $key = $term ? $term['taxonomy'] . ':' . $term['id'] : 'all';
    if (!isset($cache[$key])) {
        $q = ['type' => 'post', 'status' => 'publish', 'limit' => 500, 'count' => false, 'orderby' => 'published_at', 'order' => 'DESC'];
        if ($term) {
            $q['term'] = LL::withChildren($term);
        }
        $cache[$key] = Posts::query($q)['items'];
    }
    return $cache[$key];
}

function ll_videos(array $post): array
{
    $items = [];
    foreach ((array)($post['fields']['videos'] ?? []) as $r) {
        $url = (string)($r['video'] ?? '');
        if ($url && preg_match('~(?:v=|youtu\.be/|embed/|shorts/)([\w-]{11})~', $url, $m)) {
            $items[] = [$url, $m[1]];
        }
    }
    if (count($items) > 1 && count($items) % 2) {
        array_pop($items); // keep the grid balanced
    }
    return $items;
}

function ll_attached(array $post, ?string $type = null): array
{
    $ids = array_values(array_filter(array_map('intval', (array)($post['fields']['attach'] ?? []))));
    if (!$ids) {
        return [];
    }
    Posts::prime($ids);
    $out = [];
    foreach ($ids as $id) {
        $p = Posts::find($id);
        if ($p && $p['status'] === 'publish' && ($type === null || $p['type'] === $type)) {
            $out[] = $p;
        }
    }
    return $out;
}

/**
 * Filter box of a country or role archive: gender, age (living), living or deceased, and role (country archives).
 * A plain GET form: every option shows how many leaders it would leave, given the other filters.
 */
function ll_filter_box(array $term, array $ctx): string
{
    $all = LL::termLeaders($term);
    if (!$all) {
        return '';
    }
    $f = LL::filterArgs();
    $base = LL::archiveBase($ctx);
    $radios = static function (string $name, string $legend, array $opts) use ($f): string {
        $h = '<fieldset class="ll-filter-group"><legend class="ll-filter-legend">' . e($legend) . '</legend>';
        $cur = $f[$name] ?? '';
        $h .= '<label class="ll-filter-opt"><input type="radio" name="' . e($name) . '" value=""' . ($cur === '' ? ' checked' : '') . '> <span>Any</span></label>';
        foreach ($opts as $val => [$label, $n]) {
            if (!$n && $cur !== (string)$val) {
                continue;
            }
            $h .= '<label class="ll-filter-opt"><input type="radio" name="' . e($name) . '" value="' . e((string)$val) . '"' . ($cur === (string)$val ? ' checked' : '')
                . '> <span>' . e($label) . '</span> <span class="ll-filter-count">' . (int)$n . '</span></label>';
        }
        return $h . '</fieldset>';
    };
    $out = '';
    // Gender
    $pool = LL::applyFilters($all, $f, 'gender');
    $opts = [];
    foreach (Terms::all('gender') as $g) {
        $opts[$g['slug']] = [$g['name'], count(array_filter($pool, static fn($p) => in_array($g['slug'], LL::termSlugs($p, 'gender'), true)))];
    }
    $out .= $radios('gender', 'Gender', $opts);
    // Age (living leaders)
    $pool = LL::applyFilters($all, $f, 'age');
    $opts = [];
    foreach (LL::AGE_BUCKETS as $key => [$label, $lo, $hi]) {
        $opts[$key] = [$label, count(array_filter($pool, static function ($p) use ($lo, $hi) {
            $a = LL::ageOf($p);
            return $a !== null && $a >= $lo && $a <= $hi;
        }))];
    }
    $out .= $radios('age', 'Age (living leaders)', $opts);
    // Living or deceased
    $pool = LL::applyFilters($all, $f, 'status');
    $dead = count(array_filter($pool, [LL::class, 'deceased']));
    $out .= $radios('status', 'Status', ['living' => ['Living', count($pool) - $dead], 'deceased' => ['Deceased', $dead]]);
    // Role (country archives only)
    if ($term['taxonomy'] === 'nationality') {
        $pool = LL::applyFilters($all, $f, 'role');
        $n = [];
        $names = [];
        foreach ($pool as $p) {
            foreach ($p['terms']['role'] ?? [] as $r) {
                $n[$r['slug']] = ($n[$r['slug']] ?? 0) + 1;
                $names[$r['slug']] = $r['name'];
            }
        }
        uasort($names, static fn($a, $b) => strcasecmp((string)$a, (string)$b));
        $cur = $f['role'] ?? '';
        $sel = '<option value="">All roles</option>';
        foreach ($names as $slug => $name) {
            $sel .= '<option value="' . e((string)$slug) . '"' . ($cur === (string)$slug ? ' selected' : '') . '>' . e(html_entity_decode((string)$name, ENT_QUOTES, 'UTF-8')) . ' (' . (int)$n[$slug] . ')</option>';
        }
        $out .= '<fieldset class="ll-filter-group"><legend class="ll-filter-legend">Role</legend><select class="ll-filter-select" name="role" aria-label="Role">' . $sel . '</select></fieldset>';
    }
    $shown = count(LL::applyFilters($all, $f));
    $head = '<div class="ll-filter-head"><p class="ll-filter-title">Filter leaders</p>'
        . ($f ? '<a class="ll-filter-clear" href="' . e($base) . '">Clear all</a>' : '') . '</div>';
    return '<details class="ll-filter-box" open><summary class="ll-filter-summary">Filters' . ($f ? ' (' . count($f) . ')' : '') . '</summary>'
        . '<form class="ll-filter" method="get" action="' . e($base) . '" onchange="this.submit()">' . $head . $out
        . '<p class="ll-filter-result">' . $shown . ' of ' . count($all) . ' leaders</p>'
        . '<button type="submit" class="ll-btn ll-filter-apply">Show leaders</button></form></details>';
}

function ll_img(?int $mediaId, string $class = '', array $extra = []): string
{
    $m = $mediaId ? Media::find($mediaId) : null;
    if (!$m) {
        return '';
    }
    $attrs = ['class' => trim('e-image-base e-default-img ' . $class), 'src' => Media::url($m), 'width' => $extra['width'] ?? ($m['width'] ?: null),
        'height' => $extra['height'] ?? ($m['height'] ?: null), 'alt' => $extra['alt'] ?? $m['alt']] + $extra;
    $h = '<img data-e-type="widget"';
    foreach ($attrs as $k => $v) {
        if ($v !== null) {
            $h .= ' ' . $k . '="' . e((string)$v) . '"';
        }
    }
    return $h . '>';
}

Hooks::add('template_tag', static function ($v, string $name, string $arg, array $ctx, bool $raw, string $filter) {
    if ($name !== 'll') {
        return $v;
    }
    $post = $ctx['post'] ?? null;
    $term = $ctx['ll_term'] ?? $ctx['term'] ?? null;
    [$key, $param] = array_pad(explode(':', $arg, 2), 2, '');
    $f = $post['fields'] ?? [];
    switch ($key) {
        case 'nat_name':
            return e(LL::natTerm($post ?? [])['name'] ?? '');
        case 'nat_url':
            $n = LL::natTerm($post ?? []);
            return $n ? e(Terms::link($n)) : '';
        case 'flag':
            $n = LL::natTerm($post ?? []);
            return $n ? ll_img((int)($n['fields']['ll_flag'] ?? 0), $param, ['loading' => 'lazy']) : '';
        case 'image':
            // {{{ll:image:field_name:css-class}}}, an image field of the item (or of the archive term)
            [$field, $cls] = array_pad(explode(':', $param, 2), 2, '');
            $id = (int)($f[$field] ?? 0) ?: (int)($term['fields'][$field] ?? 0);
            return ll_img($id, $cls);
        case 'term_name':
            return e($term['name'] ?? '');
        case 'term_url':
            return $term ? e(Terms::link($term)) : '';
        case 'term_flag':
            return $term ? ll_img((int)($term['fields']['ll_flag'] ?? 0), $param ?: 'll-flag') : '';
        case 'filter_box':
            return $term ? ll_filter_box($term, $ctx) : '';
        case 'photo':
            // {{{ll:photo:css-class}}}; |hero = above the fold (no lazy loading, empty alt as on the old site)
            $hero = $filter === 'hero';
            $extra = ['loading' => $hero ? null : 'lazy'] + ($hero ? ['alt' => ''] : []);
            if (ctype_digit($filter)) {
                $extra += ['width' => $filter, 'height' => $filter];
            }
            if ($post && (empty($post['featured_media_id']) || !Media::find((int)$post['featured_media_id']))) {
                return '<img data-e-type="widget" class="' . e(trim('e-image-base e-default-img ' . $param)) . '">'; // empty slot keeps the layout (as on the old site)
            }
            return $post ? ll_img((int)$post['featured_media_id'], $param, $extra) : '';
        case 'excerpt':
            // Manual excerpt, else the first 30 words of the content + "…" (as on the old site).
            $x = trim((string)($post['excerpt'] ?? ''));
            if ($x === '' && $post) {
                $html = (string)preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', (string)$post['content']);
                $html = (string)preg_replace('#</?(p|h[1-6]|li|ul|ol|div|br|blockquote|figure|figcaption|tr|td|th|table|section)\b[^>]*>#i', ' ', $html);
                $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $words = preg_split('/[\n\r\t ]+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
                $n = (int)($param ?: 30);
                $x = implode(' ', array_slice($words, 0, $n)) . (count($words) > $n ? '…' : '');
            }
            return e(html_entity_decode($x, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        case 'author':
            if (!empty($f['_author_name'])) {
                return e((string)$f['_author_name']);
            }
            $a = !empty($post['author_id']) ? \Slate\DB::row('SELECT display_name FROM {{users}} WHERE id = :id', ['id' => (int)$post['author_id']]) : null;
            return e($a['display_name'] ?? '');
        case 'born':
            return e(LL::date($f['birth_date'] ?? null));
        case 'died':
            return e(LL::date($f['death_date'] ?? null));
        case 'city':
            return e(LL::termsOf($post ?? [], 'location')[0]['name'] ?? '');
        case 'role_names':
            return e(implode(' · ', array_slice(array_column(LL::termsOf($post ?? [], 'role'), 'name'), 0, 3)));
        case 'toc':
            if (!$post) {
                return '';
            }
            $items = [['about', 'About ' . $post['title']]];
            foreach ((array)($f['biography'] ?? []) as $r) {
                if (!empty($r['section_name'])) {
                    $items[] = ['bio-' . LL::slug((string)$r['section_name']), (string)$r['section_name']];
                }
            }
            if (!empty($f['awards'])) {
                $items[] = ['awards', 'Awards and recognition'];
            }
            if (!empty($f['videos'])) {
                $items[] = ['videos', 'Videos'];
            }
            if (!empty($f['attach'])) {
                $items[] = ['work', 'Organizations, books and events'];
            }
            if (!empty($f['faqs'])) {
                $items[] = ['faqs', 'Frequently asked questions'];
            }
            if (!empty($f['citations'])) {
                $items[] = ['sources', 'Sources'];
            }
            return '<nav class="ll-toc" aria-label="On this page"><ol>' . implode('', array_map(static fn($i) => '<li><a href="#' . e($i[0]) . '">' . e($i[1]) . '</a></li>', $items)) . '</ol></nav>';
        case 'biography':
            $h = '';
            foreach ((array)($f['biography'] ?? []) as $r) {
                $t = (string)($r['section_name'] ?? '');
                $d = (string)($r['section_description'] ?? '');
                $h .= '<div class="biography-section" id="' . e('bio-' . LL::slug($t)) . '">' . ($t !== '' ? '<h2 class="biography-section-title">' . e($t) . '</h2>' : '')
                    . ($d !== '' ? '<div class="biography-section-content">' . Sanitizer::html($d) . '</div>' : '') . '</div>';
            }
            return $h;
        case 'awards':
            if (empty($f['awards'])) {
                return '';
            }
            $h = '<div class="biography-section biography-awards-section" id="awards"><h2 class="biography-section-title">Awards &amp; Recognition</h2><div class="biography-section-content">';
            foreach ((array)$f['awards'] as $r) {
                $h .= '<div class="award-item">';
                if (!empty($r['award_name'])) {
                    $h .= '<h3 class="award-title">' . e((string)$r['award_name']) . (!empty($r['award_year']) ? ' (' . e((string)$r['award_year']) . ')' : '') . '</h3>';
                }
                if (!empty($r['award_description'])) {
                    $h .= '<p class="award-description">' . e((string)$r['award_description']) . '</p>';
                }
                $h .= '</div>';
            }
            return $h . '</div></div>';
        case 'videos':
            $items = $post ? ll_videos($post) : [];
            if (!$items) {
                return '';
            }
            $h = '';
            foreach ($items as $i => [$url, $id]) {
                $h .= '<a class="ll-video" data-yt="' . e($id) . '" href="' . e($url) . '" target="_blank" rel="noopener"><img loading="lazy" src="https://i.ytimg.com/vi/' . e($id) . '/hqdefault.jpg" width="480" height="360" decoding="async" alt="' . e(sprintf('Video %d about %s', $i + 1, $post['title'])) . '"><span>Play video</span></a>';
            }
            return '<div class="ll-videos" id="videos">' . $h . '</div><script>document.addEventListener("click",function(e){var a=e.target.closest(".ll-video[data-yt]");if(!a)return;e.preventDefault();var f=document.createElement("iframe");f.src="https://www.youtube-nocookie.com/embed/"+a.dataset.yt+"?autoplay=1&rel=0";f.title=a.querySelector("img").alt;f.allow="autoplay; encrypted-media; picture-in-picture; fullscreen";f.allowFullscreen=true;f.className="ll-video-frame";a.replaceWith(f)});</script>';
        case 'faqs':
            $src = $param === 'term' || (!$post && $term) ? ($term['fields'] ?? []) : $f;
            return ll_faq_html((array)($src['faqs'] ?? []));
        case 'sources':
            $h = '';
            foreach ((array)($f['citations'] ?? []) as $r) {
                $c = trim((string)($r['citation'] ?? ''));
                if ($c === '') {
                    continue;
                }
                if (preg_match('~^(.*?)\s*[-–]\s*(https?://\S+)\s*$~u', $c, $m)) {
                    $host = preg_replace('~^www\.~', '', (string)parse_url($m[2], PHP_URL_HOST));
                    $h .= '<li><a href="' . e($m[2]) . '" target="_blank" rel="nofollow noopener">' . e($m[1] ?: $host) . '</a> <span>' . e($host) . '</span></li>';
                } else {
                    $h .= '<li>' . e($c) . '</li>';
                }
            }
            return $h !== '' ? '<ol class="ll-sources" id="sources">' . $h . '</ol>' : '';
        case 'highlights':
            $h = '';
            foreach ((array)($term['fields']['ll_highlights'] ?? []) as $i => $r) {
                if (empty($r['title'])) {
                    continue;
                }
                $h .= '<div class="ll-hl"><span class="ll-hl-num">' . sprintf('%02d', $i + 1) . '</span><h3>' . e((string)$r['title']) . '</h3><p>' . e((string)($r['text'] ?? '')) . '</p></div>';
            }
            return $h !== '' ? '<div class="ll-highlights">' . $h . '</div>' : '';
        case 'count_num':
        case 'count_label':
            $n = $term ? (LL::counts()[(int)$term['id']] ?? 0) : 0;
            if ($key === 'count_num') {
                return $n ? number_format($n) : '–';
            }
            return e($n ? number_format($n) . ($n === 1 ? ' leader' : ' leaders') : 'Your nomination could be first');
        case 'roles_html':
            if (!$term) {
                return '';
            }
            $h = '';
            foreach (array_slice(LL::countryRoles($term), 0, 6) as [$r, $n]) {
                $h .= '<a href="' . e(url($term['slug'] . '/role/' . $r['slug'] . '/')) . '">' . e($r['name']) . ' <span>' . (int)$n . '</span></a> ';
            }
            return $h;
        case 'pager':
            $p = LL::pager();
            $link = static fn(int $n) => e(rtrim($p['base'] ?? '', '/') . '/' . ($n > 1 ? $n . '/' : ''));
            if (str_starts_with($param, 'loop:')) {
                [, $layout, $navCls, $prevL, $nextL] = array_pad(explode(':', $param, 5), 5, '');
                $prevL = e($prevL !== '' ? $prevL : 'Previous');
                $nextL = e($nextL !== '' ? $nextL : 'Next');
                $cls = preg_replace('/^(slatekit-element slatekit-element-)(\S+) (.*)$/', '$1$2 e-con e-atomic-element e-pagination-base $3', 'slatekit-element slatekit-element-' . trim($navCls)) . ' e-default-nav';
                if (!$p || $p['pages'] <= 1) {
                    return '<nav data-e-type="e-pagination" class="' . e($cls) . '" aria-label="Pagination" style="display: none;"> <a data-e-type="e-pagination-prev" class="ll-page-btn e-pagination-prev-base e-default-a" aria-label="Previous page" aria-disabled="true" tabindex="-1" data-e-pagination="prev"> <span data-e-type="widget" class="e-paragraph-base e-default-span">' . $prevL . '</span> </a> <a data-e-type="e-pagination-next" class="ll-page-btn e-pagination-next-base e-default-a" aria-label="Next page" aria-disabled="true" tabindex="-1" data-e-pagination="next"> <span data-e-type="widget" class="e-paragraph-base e-default-span">' . $nextL . '</span> </a> </nav>';
                }
                $cur = $p['page'];
                // Page links keep the visitor's archive filters.
                $q = static function (int $n) use ($p): string {
                    $qs = LL::filterArgs();
                    if ($n > 1) {
                        $qs[$p['param']] = $n;
                    }
                    return e($p['base'] . ($qs ? '?' . http_build_query($qs) : ''));
                };
                $ctl = ' aria-controls="e-collection-loop-layout-' . e($layout) . '"';
                $h = '<nav data-e-type="e-pagination" class="' . e($cls) . '" aria-label="Pagination"> <span class="slatekit-screen-only" role="status" aria-live="polite" data-e-pagination-status>Page ' . $cur . ' of ' . $p['pages'] . '</span> ';
                $h .= $cur > 1 ? '<a data-e-type="e-pagination-prev" class="ll-page-btn e-pagination-prev-base e-default-a" aria-label="Previous page"' . $ctl . ' href="' . $q($cur - 1) . '" data-e-pagination-link data-e-pagination="prev">'
                    : '<a data-e-type="e-pagination-prev" class="ll-page-btn e-pagination-prev-base e-default-a e--disabled" aria-label="Previous page"' . $ctl . ' aria-disabled="true" tabindex="-1" data-e-pagination="prev">';
                $h .= ' <span data-e-type="widget" class="e-paragraph-base e-default-span">' . $prevL . '</span> </a> ';
                // Page numbers: first, last and two either side of the current page, gaps shown as an ellipsis.
                $shown = [];
                for ($i = 1; $i <= $p['pages']; $i++) {
                    if ($i === 1 || $i === $p['pages'] || abs($i - $cur) <= 2) {
                        $shown[] = $i;
                    }
                }
                $h .= '<span class="ll-page-nums">';
                $prevN = 0;
                foreach ($shown as $i) {
                    if ($prevN && $i - $prevN > 1) {
                        $h .= '<span class="ll-page-gap" aria-hidden="true">…</span>';
                    }
                    $h .= $i === $cur ? '<span class="ll-page-num is-current" aria-current="page"><span class="slatekit-screen-only">Page </span>' . $i . '</span>'
                        : '<a class="ll-page-num" href="' . $q($i) . '"' . $ctl . ' data-e-pagination-link><span class="slatekit-screen-only">Page </span>' . $i . '</a>';
                    $prevN = $i;
                }
                $h .= '</span> ';
                $h .= $cur < $p['pages'] ? '<a data-e-type="e-pagination-next" class="ll-page-btn e-pagination-next-base e-default-a" aria-label="Next page"' . $ctl . ' href="' . $q($cur + 1) . '" data-e-pagination-link data-e-pagination="next">'
                    : '<a data-e-type="e-pagination-next" class="ll-page-btn e-pagination-next-base e-default-a e--disabled" aria-label="Next page"' . $ctl . ' aria-disabled="true" tabindex="-1" data-e-pagination="next">';
                return $h . ' <span data-e-type="widget" class="e-paragraph-base e-default-span">' . $nextL . '</span> </a> </nav>';
            }
            if ($param === 'classic') {
                // Theme pagination of type archives: /books/page/2/
                if (!$p || $p['pages'] <= 1) {
                    return '';
                }
                $r = $p;
                $at = static fn(int $n) => e(rtrim($p['base'], '/') . '/' . ($n > 1 ? 'page/' . $n . '/' : ''));
                $cur = (int)$r['page'];
                return '<nav class="pagination"><div class="nav-previous">' . ($cur > 1 ? '<a href="' . $at($cur - 1) . '"><span class="meta-nav">←</span> Previous</a>' : '')
                    . '</div><div class="nav-next">' . ($cur < $r['pages'] ? '<a href="' . $at($cur + 1) . '">Next <span class="meta-nav">→</span></a>' : '') . '</div></nav>';
            }
            if ($param === 'numbers') {
                if (!$p || $p['pages'] <= 1) {
                    return '';
                }
                $cur = $p['page'];
                $h = '<div class="e-load-more-anchor" data-page="' . $cur . '" data-max-page="' . $p['pages'] . '" data-next-page="' . ($cur < $p['pages'] ? $link($cur + 1) : '') . '"></div>';
                $h .= '<nav class="slatekit-pagination" aria-label="Pagination"> ';
                $h .= $cur > 1 ? '<a class="page-numbers prev" href="' . $link($cur - 1) . '">Previous</a> ' : '<span class="page-numbers prev">Previous</span> ';
                for ($i = 1; $i <= $p['pages']; $i++) {
                    $h .= $i === $cur ? '<span aria-current="page" class="page-numbers current"><span class="slatekit-screen-only">Page</span>' . $i . '</span> '
                        : '<a class="page-numbers" href="' . $link($i) . '"><span class="slatekit-screen-only">Page</span>' . $i . '</a> ';
                }
                $h .= $cur < $p['pages'] ? '<a class="page-numbers next" href="' . $link($cur + 1) . '">Next</a> ' : '<span class="page-numbers next">Next</span> ';
                return $h . '</nav>';
            }
            if (!$p || $p['pages'] <= 1) {
                return '';
            }
            $h = '<nav class="ll-pager" aria-label="Pagination">';
            $h .= $p['page'] > 1 ? '<a class="ll-page-btn" aria-label="Previous page" href="' . $link($p['page'] - 1) . '">Previous</a>' : '';
            $h .= '<span class="ll-page-info">Page ' . $p['page'] . ' of ' . $p['pages'] . '</span>';
            $h .= $p['page'] < $p['pages'] ? '<a class="ll-page-btn" aria-label="Next page" href="' . $link($p['page'] + 1) . '">Next</a>' : '';
            return $h . '</nav>';
    }
    return '';
});

// {{#if ll:has_videos}} …
Hooks::add('template_lookup', static function ($v, string $expr, array $ctx) {
    if (!str_starts_with($expr, 'll:')) {
        return $v;
    }
    $post = $ctx['post'] ?? [];
    $term = $ctx['ll_term'] ?? $ctx['term'] ?? null;
    $f = $post['fields'] ?? [];
    return match (substr($expr, 3)) {
        'has_videos' => (bool)ll_videos($post),
        'has_awards' => !empty($f['awards']),
        'has_bio' => !empty($f['biography']),
        'has_faqs' => !empty($f['faqs']),
        'has_sources' => !empty($f['citations']),
        'has_attached' => (bool)ll_attached($post),
        'has_orgs' => (bool)ll_attached($post, 'organizations'),
        'has_books' => (bool)ll_attached($post, 'books'),
        'has_events' => (bool)ll_attached($post, 'events'),
        'has_similar' => (bool)LL::collection('similar', $ctx, []),
        'has_flag' => !empty(LL::natTerm($post)['fields']['ll_flag']),
        'died' => !empty($f['death_date']),
        'term_has_leaders' => $term && LL::termLeaders($term),
        'filters_on' => $term && in_array($term['taxonomy'], ['nationality', 'role'], true),
        'filters_active' => (bool)LL::filterArgs(),
        'term_has_featured' => $term && LL::collection('term_featured', $ctx, []),
        'term_faqs' => !empty($term['fields']['faqs']),
        'archive_has_posts' => (bool)ll_archive_posts($ctx),
        'country_has_more_roles' => $term && $term['taxonomy'] === 'nationality' && count(LL::countryRoles($term)) > 20,
        default => null,
    };
});

// List settings in Slate's page editor (core filter "template_block_args"): what team members may change on these lists.
Hooks::add('template_block_args', static function ($schema, string $name, array $args = []) {
    if ($name === 'll_terms') {
        return ['label' => 'Group of terms', 'args' => [
            'taxonomy' => ['label' => 'Taxonomy', 'type' => 'taxonomy', 'default' => 'role'],
            'slugs' => ['label' => 'Terms to show', 'type' => 'terms', 'taxonomy_arg' => 'taxonomy', 'help' => 'Leave all unticked to show every term.'],
            'orderby' => ['label' => 'Order', 'type' => 'select', 'options' => ['name' => 'Name A to Z', 'list' => 'As stored'], 'default' => 'name'],
            'nonempty' => ['label' => 'Only terms with leaders', 'type' => 'toggle'],
        ]];
    }
    if ($name === 'll_leaders') {
        return ['label' => 'Leaders', 'args' => [
            'source' => ['label' => 'Show', 'type' => 'select', 'default' => 'recent', 'options' => [
                'recent' => 'Newest leaders with a photo', 'latest' => 'Newest leaders', 'featured' => 'Featured leaders', 'wall' => 'Wall of fame',
                'similar' => 'Similar to the current leader (same roles)', 'term' => 'Leaders of the current country or role',
                'term_featured' => 'Featured leaders of the current country or role', 'country_faces' => 'Faces of the current country',
                'term_all' => 'Leaders of the current country or role, featured first',
                'kp' => 'Leaders for the current keyword page']],
            'limit' => ['label' => 'How many', 'type' => 'number', 'min' => 1, 'max' => 100],
            'per' => ['label' => 'Per page (adds page links; overrides Settings › Items per page)', 'type' => 'number', 'min' => 1, 'max' => 100],
            'paged' => ['label' => 'Page links (Per page empty = Settings › Items per page)', 'type' => 'toggle'],
            'filters' => ['label' => 'Apply the visitor\'s filters (archive filter box)', 'type' => 'toggle'],
        ]];
    }
    if ($name === 'll_posts') {
        return ['label' => 'Articles', 'args' => [
            'source' => ['label' => 'Show', 'type' => 'select', 'default' => 'related', 'options' => [
                'related' => 'Related to the current item (newest if none)', 'recent' => 'Newest articles', 'archive' => 'This listing\'s articles', 'type' => 'Items of a content type']],
            'type' => ['label' => 'Content type (for "Items of a content type")', 'type' => 'post_type'],
            'limit' => ['label' => 'How many', 'type' => 'number', 'min' => 1, 'max' => 100],
            'per' => ['label' => 'Per page (listings)', 'type' => 'number', 'min' => 1, 'max' => 100],
        ]];
    }
    if ($name === 'll_attached') {
        return ['label' => 'Linked items of the leader', 'args' => [
            'type' => ['label' => 'Content type', 'type' => 'post_type'],
            'limit' => ['label' => 'How many', 'type' => 'number', 'min' => 1, 'max' => 100, 'default' => 12],
        ]];
    }
    if ($name === 'll_country_roles') {
        return ['label' => 'Roles in the country', 'args' => [
            'from' => ['label' => 'Start at role number (0 is the first)', 'type' => 'number', 'min' => 0, 'max' => 1000],
            'limit' => ['label' => 'How many', 'type' => 'number', 'min' => 1, 'max' => 1000, 'default' => 100],
        ]];
    }
    if ($name === 'll_countries') {
        return ['label' => 'Countries', 'args' => [
            'orderby' => ['label' => 'Sort by', 'type' => 'select', 'options' => ['name' => 'Name', 'count' => 'Number of leaders'], 'default' => 'name'],
            'order' => ['label' => 'Direction (when sorted by name)', 'type' => 'select', 'options' => ['asc' => 'A to Z', 'desc' => 'Z to A'], 'default' => 'asc'],
            'all' => ['label' => 'Include countries without leaders', 'type' => 'toggle'],
        ]];
    }
    return $schema;
});

Hooks::add('template_block', static function ($html, string $name, array $args, array $ctx, callable $render, callable $else) {
    $loop = static function (array $items, array $extra = []) use ($ctx, $render, $else): string {
        if (!$items) {
            return $else($ctx);
        }
        $out = '';
        $n = count($items);
        foreach (array_values($items) as $i => $p) {
            $out .= $render(['post' => $p, 'index' => $i + 1, 'count' => $n] + $extra + $ctx);
        }
        return $out;
    };
    switch ($name) {
        case 'll_leaders':
            $list = LL::collection((string)($args['source'] ?? 'recent'), $ctx, $args);
            if (empty($args['per']) && !empty($args['paged'])) {
                // No loop override: Slate's own Settings › Homepage & reading › Items per page.
                $args['per'] = max(1, (int)Options::get('posts_per_page', 12));
            }
            if (!empty($args['per'])) {
                $term = $ctx['term'] ?? null;
                $base = $term ? (string)parse_url(Terms::link($term), PHP_URL_PATH)
                    : (string)parse_url(Posts::permalink($ctx['post'] ?? ['type' => 'page', 'slug' => '', 'id' => 0]), PHP_URL_PATH);
                if ($term && $term['taxonomy'] === 'role' && ($nat = LL::urlNat())) {
                    $base = url($nat . '/role/' . $term['slug'] . '/');
                }
                $param = !empty($args['loop']) ? 'e-page-' . preg_replace('/[^a-z0-9]/', '', (string)$args['loop']) : '';
                $page = $param !== '' && isset($_GET[$param]) ? max(1, (int)$_GET[$param]) : LL::$page;
                $list = LL::paginate($list, (int)$args['per'], $base, $page, $param);
            } elseif (!empty($args['limit'])) {
                $list = array_slice($list, 0, (int)$args['limit']);
            }
            return $loop($list);
        case 'll_attached':
            return $loop(array_slice(ll_attached($ctx['post'] ?? [], isset($args['type']) ? (string)$args['type'] : null), 0, (int)($args['limit'] ?? 12)));
        case 'll_posts':
            if (($args['source'] ?? '') === 'type' && !empty($args['type'])) {
                // A post type's listing (/books/): newest first, ties in creation order, /page/N/ pagination.
                $type = preg_replace('/[^a-z0-9_-]/', '', (string)$args['type']);
                $items = [];
                for ($pg = 1; $pg < 20; $pg++) {
                    $chunk = Posts::query(['type' => $type, 'limit' => 500, 'page' => $pg, 'count' => false, 'orderby' => 'published_at', 'order' => 'DESC'])['items'];
                    $items = array_merge($items, $chunk);
                    if (count($chunk) < 500) {
                        break;
                    }
                }
                usort($items, static fn($a, $b) => [strtotime((string)$b['published_at']), (int)$a['id']] <=> [strtotime((string)$a['published_at']), (int)$b['id']]);
                return $loop(LL::paginate($items, (int)($args['per'] ?? 12), url(trim((string)(\Slate\ContentModel::type($type)['rewrite'] ?? $type), '/') . '/')));
            }
            if (($args['source'] ?? '') === 'archive') {
                // Blog listing / topic / tag archive: newest first, paginated (?e-page-<loop>=N like the old site).
                $list = ll_archive_posts($ctx);
                $param = !empty($args['loop']) ? 'e-page-' . preg_replace('/[^a-z0-9]/', '', (string)$args['loop']) : '';
                $page = $param !== '' && isset($_GET[$param]) ? max(1, (int)$_GET[$param]) : LL::$page;
                $base = isset($ctx['term']) && $ctx['term'] ? (string)parse_url(Terms::link($ctx['term']), PHP_URL_PATH) : url('blog/');
                return $loop(LL::paginate($list, (int)($args['per'] ?? 12), $base, $page, $param));
            }
            $post = $ctx['post'] ?? [];
            $ids = array_values(array_filter(array_map('intval', (array)($post['fields']['related_posts'] ?? []))));
            $limit = (int)($args['limit'] ?? 4);
            if ($ids && ($args['source'] ?? 'related') !== 'recent') {
                Posts::prime($ids);
                $items = array_values(array_filter(array_map(static fn($id) => Posts::find($id), $ids), static fn($p) => $p && $p['status'] === 'publish'));
            } else {
                $items = Posts::query(['type' => 'post', 'limit' => $limit, 'count' => false])['items'];
            }
            return $loop(array_slice($items, 0, $limit));
        case 'll_roles':
            $post = $ctx['post'] ?? [];
            $roles = LL::termsOf($post, 'role');
            if (!empty($args['limit'])) {
                $roles = array_slice($roles, 0, (int)$args['limit']);
            }
            $items = array_map(static fn($t) => ['name' => $t['name'], 'slug' => $t['slug'], 'url' => Terms::link($t), 'fields' => $t['fields']], $roles);
            if (!$items) {
                return $else($ctx);
            }
            $out = '';
            foreach ($items as $i => $it) {
                $out .= $render(['item' => $it, 'index' => $i + 1, 'count' => count($items)] + $ctx);
            }
            return $out;
        case 'll_countries':
            $out = '';
            // Countries with leaders (all=1: every country), by name (order=asc|desc) or by leader count (orderby=count).
            $nats = array_values(array_filter(LL::nations(), static fn($t) => !empty(LL::counts()[(int)$t['id']]) || !empty($args['all'])));
            if (($args['orderby'] ?? 'name') === 'count') {
                usort($nats, static fn($a, $b) => [-(LL::counts()[(int)$a['id']] ?? 0), $a['name']] <=> [-(LL::counts()[(int)$b['id']] ?? 0), $b['name']]);
            } else {
                usort($nats, static fn($a, $b) => strcasecmp($a['name'], $b['name']) * (($args['order'] ?? 'asc') === 'desc' ? -1 : 1));
            }
            foreach ($nats as $i => $t) {
                LL::$natCtx = $t['slug'];
                $out .= $render(['ll_term' => $t, 'index' => $i + 1, 'count' => count($nats)] + $ctx);
            }
            LL::$natCtx = null;
            return $out !== '' ? $out : $else($ctx);
        case 'll_terms':
            // {{#ll_terms taxonomy=role slugs=a,b,c orderby=name}} {{item.name}} {{item.url}} {{item.count_num}} {{/ll_terms}}
            $tax = (string)($args['taxonomy'] ?? 'role');
            $want = array_filter(array_map('trim', explode(',', (string)($args['slugs'] ?? ''))));
            $terms = array_values(array_filter(Terms::all($tax), static fn($t) => (!$want || in_array($t['slug'], $want, true)) && (empty($args['nonempty']) || (int)$t['count'] > 0)));
            if (($args['orderby'] ?? 'name') === 'name') {
                usort($terms, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
            }
            if (!$terms) {
                return $else($ctx);
            }
            $out = '';
            foreach ($terms as $i => $t) {
                $n = LL::counts()[(int)$t['id']] ?? 0;
                $out .= $render(['item' => ['name' => $t['name'], 'slug' => $t['slug'], 'url' => Terms::link($t), 'count' => $n, 'count_num' => $n ? number_format($n) : '–',
                    'fields' => $t['fields'] ?? []], 'index' => $i + 1, 'count' => count($terms)] + $ctx);
            }
            return $out;
        case 'll_country_roles':
            $nat = $ctx['ll_term'] ?? $ctx['term'] ?? null;
            if (!$nat || $nat['taxonomy'] !== 'nationality') {
                return $else($ctx);
            }
            $rows = array_slice(LL::countryRoles($nat), (int)($args['from'] ?? 0), (int)($args['limit'] ?? 100));
            if (!$rows) {
                return $else($ctx);
            }
            $out = '';
            foreach ($rows as $i => [$r, $n]) {
                $out .= $render(['item' => ['name' => $r['name'], 'slug' => $r['slug'], 'url' => url($nat['slug'] . '/role/' . $r['slug'] . '/'), 'count' => $n,
                    'fields' => $r['fields'] ?? []], 'index' => $i + 1, 'count' => count($rows)] + $ctx);
            }
            return $out;
    }
    return $html;
});
