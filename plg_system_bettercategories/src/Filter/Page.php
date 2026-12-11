<?php

/**
 * @package     Merserwis.Plugin
 * @subpackage  System.bettercategories
 *
 * Filters on a store category page: the panel (a GET form, so it works without JavaScript too),
 * the bar above the products (total, chosen filters as removable chips, the button of the drawer)
 * and the product list of Gridbox rendered again for the matching products.
 */

namespace Merserwis\Plugin\System\BetterCategories\Filter;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Uri\Uri;
use Joomla\Registry\Registry;
use Merserwis\Plugin\System\BetterCategories\Extension\BetterCategories;

final class Page
{
    /** Where the list of subcategories goes when it is placed "above the products" (an element: Gridbox's minifying drops comments). */
    public const MARK = '<span class="bcf-mark" hidden></span>';

    /** The start of MARK, as searched for. */
    public const MARK_START = '<span class="bcf-mark"';

    private BetterCategories $plugin;

    private Registry $params;

    private Filters $filters;

    public function __construct(BetterCategories $plugin, Registry $params)
    {
        $this->plugin  = $plugin;
        $this->params  = $params;
        $this->filters = new Filters($plugin, $params);
    }

    /** Whether the address carries a filter of this page (also when the panel is not shown). */
    public static function hasFilters(object $input): bool
    {
        foreach (array_keys($input->getArray()) as $key) {
            if (str_starts_with((string) $key, Filters::PREFIX)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The page with the filters: null when nothing changes (no filters for this page).
     *
     * @param  bool  $listHidden  the product list is hidden under the subcategories (and no filter is chosen)
     */
    public function process(string $body, int $appId, int $categoryId, array $categories, bool $listHidden): ?string
    {
        $bodyStart = stripos($body, '<body');
        if ($bodyStart === false || !GridboxList::available()) {
            return null;
        }
        if (!preg_match(GridboxList::LIST_TAG, $body, $m, PREG_OFFSET_CAPTURE, $bodyStart)) {
            return null;
        }
        $elStart = $m[0][1];
        $elEnd   = self::elementEnd($body, $elStart);
        if ($elEnd === null || !preg_match('/\sid="([A-Za-z0-9_-]+)"/', $m[0][0], $idm)) {
            return null;
        }
        $elementId = $idm[1];

        // the bar above the list: grid / list view and "show all" — also in categories without filters
        $viewToggle = (bool) $this->params->get('list_view_toggle', 1);
        $showAll    = (bool) $this->params->get('show_all', 1);
        $allMax     = max(20, min(2000, (int) $this->params->get('show_all_max', 300)));
        $all        = $showAll && Factory::getApplication()->getInput()->getInt('bc-all', 0) === 1;

        $defs = $this->forCategory($this->filters->definitions($appId), $categoryId, $categories);
        if (!$defs && !$viewToggle && !$showAll) {
            return null;
        }
        $state = $defs ? $this->filters->state($defs) : [];
        if ($listHidden && !$state) {
            return null;
        }

        $products = $this->filters->products($appId, $categoryId, $categories, $defs);
        $defs     = $this->forCategory($this->filters->definitions($appId), $categoryId, $categories);
        $min      = max(0, (int) $this->params->get('filters_min_products', 2));
        if (!$state && count($products) < max(1, $min)) {
            return null;
        }
        $result = $this->filters->apply($products, $defs, $state);
        $state  = $result['state'];
        $query  = $this->filters->queryString($defs, $state);
        if ($all) {
            $query .= ($query !== '' ? '&' : '') . 'bc-all=1';
        }

        $element = substr($body, $elStart, $elEnd - $elStart);
        $total   = count($result['ids']);
        $limit   = 0;
        if ($state || $all || $showAll) {
            [$item, $source] = GridboxList::elementConfig($appId, $elementId, $element);
            if (!$item) {
                $this->plugin->log('Filters: settings of the product list element ' . $elementId . ' not found (app ' . $appId . ')', Log::WARNING);

                return null;
            }
            $limit = max(1, (int) ($item->limit ?? 12));
        }
        if ($state || $all) {
            $list    = GridboxList::render($appId, $categoryId, $item, $result['ids'], $query, $all ? $allMax : 0);
            $total   = $list['count'];
            // the cards and the pagination: classes of Gridbox 2 / Gridbox 3
            $element = $this->replaceInner($element, 'ba-blog-posts-wrapper|ba-content-list', $list['posts']);
            $element = $this->replaceInner($element, 'ba-blog-posts-pagination-wrapper|ba-content-pagination', $list['pagination']);
            $element = $this->sortingUrl($element, $query);
        }
        $tools = $this->tools($defs, $state, $total, $limit, $viewToggle, $showAll, $all, $allMax);
        // in the row of Gridbox's sorting menu ("Default"), right before it, when the list has that row
        if ($tools !== '' && (preg_match('#<div\b[^>]*\sclass="(?:[^"]*\s)?blog-posts-sorting-wrapper[\s"][^>]*>#i', $element, $hm, PREG_OFFSET_CAPTURE)
            || preg_match('#<div\b[^>]*\sclass="(?:[^"]*\s)?(?:ba-blog-posts-header|ba-content-controls)[\s"][^>]*>#i', $element, $hm, PREG_OFFSET_CAPTURE))) {
            $at      = $hm[0][1] + strlen($hm[0][0]);
            $element = substr($element, 0, $at) . str_replace('<div class="bcf-tools">', '<div class="bcf-tools bcf-tools--sort">', $tools) . substr($element, $at);
            $tools   = '';
        }

        $position = (string) $this->params->get('filters_position', 'sidebar_left');
        $position = in_array($position, Filters::POSITIONS, true) ? $position : 'sidebar_left';
        // the drawer of phones comes from the styles at their widths (bcf-m-drawer): the same HTML for every device (1.10.0)
        $drawer   = $defs && $position === 'drawer';
        $classes  = 'bcf-pos-' . str_replace('_', '-', $position)
            . ($drawer ? ' bcf-is-drawer' : '') . ($this->params->get('filters_mobile', 'drawer') === 'drawer' ? ' bcf-m-drawer' : '')
            . ((string) $this->params->get('filters_apply', 'auto') === 'auto' ? ' bcf-auto' : '')
            . ($viewToggle ? ' bcf-view-' . ($this->params->get('list_view_default', 'grid') === 'list' ? 'list' : 'grid') : '')
            . ($all ? ' bcf-all' : '');
        $style    = $this->styleVars();
        // the visitor's own view at once (before the cards are painted), not after the deferred script
        // (exclude-deffer: Gridbox's deferred loading would move it to the end of the page)
        $early = $viewToggle ? '<script class="exclude-deffer">(function(){try{var v=localStorage.getItem("bcf-view");if(v!=="list"&&v!=="grid")return;'
            . 'document.querySelectorAll(".bcf-root.bcf-view-grid,.bcf-root.bcf-view-list").forEach(function(r){r.classList.remove("bcf-view-grid","bcf-view-list");r.classList.add("bcf-view-"+v);});}catch(e){}})()</script>' : '';

        if (!$defs) {
            // no filters in this category: the bar (view, show all) above the list only
            $block = '<div class="bcf-root bcf-nofilters ' . $classes . '"' . $style . '>' . self::MARK
                . $this->bar($defs, $result['facets'], $state, $total, false, $tools) . $early . $element . '</div>';

            return $this->head(substr($body, 0, $elStart) . $block . substr($body, $elEnd), $all);
        }

        // in one row above the products every filter opens as a menu: all closed at first
        $form  = $this->form($defs, $result['facets'], $state, $total, $classes, $style, $position === 'top' && !$drawer);
        $bar   = $this->bar($defs, $result['facets'], $state, $total, $drawer, $tools) . $early;
        // 1.11.0: what the page shows, signed, for the statistics of the filters (sent by filters.js: also from a page cache)
        if ($state && $this->params->get('filter_stats', 1)) {
            $stat = Stats::attributes($appId, $categoryId, (string) ($categories[$categoryId]->title ?? ''), $defs, $state, $result['facets'], $total,
                $this->plugin->siteDay(), $query);
            $at   = strpos($bar, '<div class="bcf-bar" data-bcf-bar');
            $bar  = $at === false ? $bar : substr_replace($bar, $stat, $at + strlen('<div class="bcf-bar" data-bcf-bar'), 0);
        }
        // the subcategories (inserted later, "above the products") go above the bar: see MARK
        $block = self::MARK . $bar . $element;

        if ($position === 'sidebar_left' || $position === 'sidebar_right') {
            $block = '<div class="bcf-root bcf-layout ' . $classes . '"' . $style . '>'
                . ($position === 'sidebar_left' ? $form : '')
                . '<div class="bcf-main">' . $block . '</div>'
                . ($position === 'sidebar_right' ? $form : '')
                . '</div>';
            $body = substr($body, 0, $elStart) . $block . substr($body, $elEnd);
        } elseif ($position === 'top' || $position === 'drawer') {
            // the subcategories above the filters
            $block = '<div class="bcf-root ' . $classes . '"' . $style . '>' . self::MARK . $form . $bar . $element . '</div>';
            $body  = substr($body, 0, $elStart) . $block . substr($body, $elEnd);
        } else {
            $block = '<div class="bcf-root ' . $classes . '"' . $style . '>' . ($drawer ? $form : '') . $block . '</div>';
            $body  = substr($body, 0, $elStart) . $block . substr($body, $elEnd);
            if (!$drawer) {
                $at = $this->anchor($body, $position, $bodyStart);
                if ($at === null) {
                    // the chosen element is not on the page: the panel goes above the products
                    $body = str_replace($block, '<div class="bcf-root ' . $classes . '"' . $style . '>' . $form . self::MARK . $bar . $element . '</div>', $body);
                } else {
                    $body = substr($body, 0, $at) . '<div class="bcf-side ' . $classes . '"' . $style . '>' . $form . '</div>' . substr($body, $at);
                }
            }
        }

        return $this->head($body, $state || $all);
    }

    /**
     * The view buttons (grid / list, an icon and its name) and "show all" / "in pages": in the row of
     * Gridbox's sorting menu when the list has one, else in the bar above the list.
     *
     * @param int $limit products on a page of the list (Gridbox element), 0 = unknown
     */
    private function tools(array $defs, array $state, int $total, int $limit, bool $viewToggle, bool $showAll, bool $all, int $allMax): string
    {
        $e   = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $out     = '';
        $allLink = '';
        if ($showAll && ($all || ($limit > 0 && $total > $limit))) {
            $url = $this->url($defs, $state);
            if ($all) {
                $allLink = '<a class="bcf-all-link" href="' . $e($url) . '" rel="nofollow">' . $e($this->filters->text('filters_label_paged', 'Show in pages')) . '</a>';
            } else {
                $url .= (str_contains($url, '?') ? '&' : '?') . 'bc-all=1';
                $label = str_replace('%d', (string) min($total, $allMax), $this->filters->text('filters_label_all', 'Show all (%d)'));
                $allLink = '<a class="bcf-all-link" href="' . $e($url) . '" rel="nofollow">' . $e($label) . '</a>';
            }
        }
        if ($viewToggle) {
            $grid = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z" fill="currentColor"/></svg>';
            $list = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M4 5h4v4H4zM10 6h10v2H10zM4 10h4v4H4zM10 11h10v2H10zM4 15h4v4H4zM10 16h10v2H10z" fill="currentColor"/></svg>';
            $out .= '<div class="bcf-view" role="group" aria-label="' . $e($this->filters->text('filters_label_view', 'View')) . '">'
                . '<button type="button" class="bcf-view-btn" data-bcf-view="grid" aria-pressed="false" title="' . $e($this->filters->text('filters_label_grid', 'Grid')) . '">' . $grid
                . '<span class="bcf-view-label">' . $e($this->filters->text('filters_label_grid', 'Grid')) . '</span></button>'
                . '<button type="button" class="bcf-view-btn" data-bcf-view="list" aria-pressed="false" title="' . $e($this->filters->text('filters_label_list', 'List')) . '">' . $list
                . '<span class="bcf-view-label">' . $e($this->filters->text('filters_label_list', 'List')) . '</span></button></div>';
        }

        // the view first, then "show all"
        $out .= $allLink;

        return $out !== '' ? '<div class="bcf-tools">' . $out . '</div>' : '';
    }

    /**
     * The filters of this category: those without a category limit, and those limited to it or one of
     * its parents — but not those that leave it (or one of its parents) out.
     */
    private function forCategory(array $defs, int $categoryId, array $categories): array
    {
        $path = [];
        for ($id = $categoryId, $guard = 0; $id > 0 && $guard < 50; $guard++) {
            $path[$id] = true;
            $id = $categories[$id]->parent ?? 0;
        }

        return array_values(array_filter($defs, fn ($def) => (!$def['categories'] || array_intersect_key(array_flip($def['categories']), $path))
            && !array_intersect_key(array_flip($def['exclude'] ?? []), $path)));
    }

    // ---------------------------------------------------------------- page parts

    /** Offset where the panel goes for "in the side column", "after the categories element" / before or after an element. */
    private function anchor(string $body, string $position, int $from): ?int
    {
        if ($position === 'column_top' || $position === 'column_bottom') {
            $list = strpos($body, '<div class="bcf-root ', $from);

            return $list === false ? null : $this->sideColumn($body, $list, $position === 'column_bottom');
        }
        if ($position === 'after_categories') {
            $pattern = '#<div\b[^>]*\sclass="(?:[^"]*\s)?ba-item-categories[\s"]#i';
        } else {
            $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $this->params->get('filters_item_id', ''));
            if ($id === '') {
                return null;
            }
            $pattern = '#<div\b[^>]*\sid="' . preg_quote($id, '#') . '"#i';
        }
        if (!preg_match($pattern, $body, $m, PREG_OFFSET_CAPTURE, $from)) {
            return null;
        }

        return $position === 'before_item' ? $m[0][1] : self::elementEnd($body, $m[0][1]);
    }

    /**
     * The start (or end) of the content of the column next to the one with the product list: the
     * Gridbox row of the list is divided into columns (e.g. 3 + 9), the side one holds the category
     * tree, contacts and the like. The column before the list is preferred, else the one after it.
     */
    private function sideColumn(string $body, int $list, bool $bottom): ?int
    {
        // the <div>s open at the product list, innermost last
        $open = [];
        if (!preg_match_all('#<(/?)div\b([^>]*)>#i', substr($body, 0, $list), $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return null;
        }
        foreach ($tags as $tag) {
            if ($tag[1][0] === '/') {
                array_pop($open);
            } else {
                $open[] = [$tag[0][1], $tag[2][0], $tag[0][1] + strlen($tag[0][0])];
            }
        }
        for ($i = count($open) - 1; $i >= 0; $i--) {
            if (!preg_match('/\sclass="(?:[^"]*\s)?column-wrapper[\s"]/', $open[$i][1])) {
                continue;
            }
            // the columns of this row: its direct child <div>s
            $children = [];
            $offset   = $open[$i][2];
            $end      = self::elementEnd($body, $open[$i][0]) ?? strlen($body);
            while ($offset < $end && preg_match('#<div\b[^>]*>#i', $body, $m, PREG_OFFSET_CAPTURE, $offset) && $m[0][1] < $end) {
                $childEnd = self::elementEnd($body, $m[0][1]);
                if ($childEnd === null) {
                    break;
                }
                $children[] = [$m[0][1], $childEnd];
                $offset     = $childEnd;
            }
            $before = $after = null;
            foreach ($children as [$a, $b]) {
                if ($b <= $list) {
                    $before = [$a, $b];
                } elseif ($a > $list && $after === null) {
                    $after = [$a, $b];
                }
            }
            $column = $before ?? $after;
            if ($column === null) {
                continue;
            }
            // inside the Gridbox column (.ba-grid-column) of that wrapper
            if (!preg_match('#<div\b[^>]*\sclass="(?:[^"]*\s)?ba-grid-column[\s"][^>]*>#i', $body, $m, PREG_OFFSET_CAPTURE, $column[0]) || $m[0][1] >= $column[1]) {
                return null;
            }
            if (!$bottom) {
                return $m[0][1] + strlen($m[0][0]);
            }
            $columnEnd = self::elementEnd($body, $m[0][1]);

            return $columnEnd === null ? null : $columnEnd - strlen('</div>');
        }

        return null;
    }

    /**
     * Styles and script of the filters, and "noindex" for filtered lists (setting). The styles go into
     * the page itself, right before the filters (1.6.13): with Gridbox's CSS minification a linked filters.css ends up in Gridbox's joined
     * file, whose address only changes with Gridbox's own version — Cloudflare and browsers then kept
     * the previous styles for a year after an update of this plugin (1.6.12).
     */
    private function head(string $body, bool $filtered): string
    {
        $root = Uri::root(true) . '/media/plg_system_bettercategories/';
        $ver  = fn (string $file) => BetterCategories::ASSET_VERSION . '.' . (int) @filemtime(JPATH_ROOT . '/media/plg_system_bettercategories/' . $file);
        // with the styles, before the filters are parsed: the script is on, so the drawer and "show more" work as drawn (without
        // a script the panel stays in the page with every option, and its form is sent the usual way)
        $css  = '<style id="bettercategories-filters">' . self::filtersCss() . '</style><script>document.documentElement.classList.add("bcf-js")</script>';
        $js   = '<script src="' . $root . 'js/filters.js?' . $ver('js/filters.js') . '" defer></script>';
        $meta = '';
        if ($filtered && $this->params->get('filters_noindex', 1)) {
            // a filtered list is a variant of the category page: followed, not indexed
            $body = preg_replace('#<meta\s+name="robots"[^>]*>#i', '', $body) ?? $body;
            $meta = '<meta name="robots" content="noindex, follow">';
        }
        $pos = stripos($body, '</head>');
        if ($pos !== false) {
            $body = substr($body, 0, $pos) . $meta . $js . substr($body, $pos);
        }
        // the styles right before the first filters element: after every style sheet of the head (Gridbox
        // joins those into one file placed there), so a theme rule as strong as ours (e.g. one for all text
        // inputs) does not win by coming later
        $bodyAt = stripos($body, '<body');
        $at     = $bodyAt === false ? false : strpos($body, '<div class="bcf-', $bodyAt);
        if ($at === false) {
            $at = stripos($body, '</head>');
        }
        if ($at !== false) {
            $body = substr($body, 0, $at) . $css . substr($body, $at);
        }

        return $body;
    }

    /** media/css/filters.css without comments and spare spaces (kept for the request). */
    public static function filtersCss(): string
    {
        static $css = null;
        if ($css === null) {
            $raw = (string) @file_get_contents(JPATH_ROOT . '/media/plg_system_bettercategories/css/filters.css');
            $raw = preg_replace('#/\*.*?\*/#s', '', $raw) ?? $raw;
            $raw = preg_replace('/\s+/', ' ', $raw) ?? $raw;
            $raw = preg_replace('/\s*([{};])\s*/', '$1', $raw) ?? $raw;
            // "</style" in a value would end the element early
            $css = str_ireplace('</style', '<\\/style', trim($raw));
        }

        return $css;
    }

    private function styleVars(): string
    {
        $vars = [];
        $width = (int) $this->params->get('filters_width', 260);
        if ($width >= 160 && $width <= 600) {
            $vars[] = '--bcf-width:' . $width . 'px';
        }
        foreach (['filters_accent' => '--bcf-accent', 'filters_bg' => '--bcf-bg', 'filters_color' => '--bcf-color'] as $key => $var) {
            $color = trim((string) $this->params->get($key, ''));
            if (preg_match('/^#[0-9a-f]{3,8}$/i', $color)) {
                $vars[] = $var . ':' . $color;
            }
        }
        $size = (int) $this->params->get('filters_font_size', 15);
        if ($size >= 10 && $size <= 30) {
            $vars[] = '--bcf-font:' . $size . 'px';
        }

        return $vars ? ' style="' . implode(';', $vars) . '"' : '';
    }

    /** The parameters that name the page in an address without SEF (index.php?option=com_gridbox&view=blog&app=…&id=…). */
    private const ROUTE_KEYS = ['option', 'view', 'app', 'id', 'Itemid', 'lang'];

    /** @return array<string, string> the parameters of the current address that route it (none with SEF) */
    private function route(): array
    {
        $out = [];
        foreach (Uri::getInstance()->getQuery(true) as $key => $value) {
            if (\in_array($key, self::ROUTE_KEYS, true) && \is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $value)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** The address of the page without the filters: its path and, without SEF, the parameters that route it. */
    private function base(): string
    {
        $route = $this->route();

        return Uri::getInstance()->toString(['path']) . ($route ? '?' . http_build_query($route, '', '&', PHP_QUERY_RFC3986) : '');
    }

    /** The address of the category with the given filters (and the visitor's sorting). */
    private function url(array $defs, array $state): string
    {
        $base  = $this->base();
        $query = $this->filters->queryString($defs, $state);
        $sort  = (string) Factory::getApplication()->getInput()->getString('sort-by', '');
        if ($sort !== '' && preg_match('/^[a-z-]+$/', $sort)) {
            $query .= ($query !== '' ? '&' : '') . 'sort-by=' . $sort;
        }

        return $base . ($query !== '' ? (str_contains($base, '?') ? '&' : '?') . $query : '');
    }

    private function form(array $defs, array $facets, array $state, int $total, string $classes, string $style, bool $menus = false): string
    {
        $e     = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $t     = fn (string $key, string $default) => $e($this->filters->text($key, $default));
        $more  = max(0, (int) $this->params->get('filters_more', 6));
        $hide  = (bool) $this->params->get('filters_hide_empty', 1);
        $count = (bool) $this->params->get('filters_counts', 1);

        $groups = '';
        foreach ($defs as $def) {
            $facet = $facets[$def['key']] ?? null;
            $s     = $state[$def['key']] ?? null;
            if (!$facet) {
                continue;
            }
            $body  = '';
            $badge = 0;
            // a parameter only a product or two of the category mention (setting) is left out
            if ($def['type'] === 'param' && !$s && ($facet['have'] ?? 0) < $def['minCount']) {
                continue;
            }
            if ($facet['range']) {
                if ($facet['min'] === null && !$s) {
                    continue;
                }
                $badge = $s ? 1 : 0;
                [$unit, $round] = $def['type'] === 'price'
                    ? [trim((string) ($this->plugin->storeCurrency()->symbol ?? '')), true]
                    : [Filters::UNITS[$def['dim']] ?? '', false];
                // pressure is shown as written in HVAC (Pa, kPa, bar) and typed back the same way
                $words = $def['type'] === 'param' && $def['dim'] === 'pa';
                if ($words) {
                    $unit = '';
                }
                $num = fn (float $v) => $words ? str_replace("\u{00A0}", ' ', $this->filters->formatValue('pa', $v)) : $this->shortNumber($v, true);
                $ph  = fn (?float $v, bool $up) => $v === null ? '' : ($round ? (string) ($up ? ceil($v) : floor($v)) : $num($v));
                $body = '<div class="bcf-range">'
                    . '<label class="bcf-range-field"><span class="bcf-range-label">' . $t('filters_label_from', 'From') . '</span>'
                    . '<input type="text" inputmode="decimal" autocomplete="off" name="' . $e($def['key']) . '-min" value="' . $e($s && $s['lo'] !== null ? $num($s['lo']) : '') . '" placeholder="' . $e($ph($facet['min'], false)) . '"></label>'
                    . '<span class="bcf-range-sep" aria-hidden="true">–</span>'
                    . '<label class="bcf-range-field"><span class="bcf-range-label">' . $t('filters_label_to', 'To') . '</span>'
                    . '<input type="text" inputmode="decimal" autocomplete="off" name="' . $e($def['key']) . '-max" value="' . $e($s && $s['hi'] !== null ? $num($s['hi']) : '') . '" placeholder="' . $e($ph($facet['max'], true)) . '"></label>'
                    . ($unit !== '' ? '<span class="bcf-unit">' . $e($unit) . '</span>' : '')
                    . '</div>';
            } else {
                $items = '';
                $shown = 0;
                $extra = 0;
                foreach ($facet['options'] as $slug => $o) {
                    if ($hide && $o['count'] === 0 && !$o['on']) {
                        continue;
                    }
                    $isExtra = $more > 0 && $shown >= $more && !$o['on'];
                    $extra  += $isExtra ? 1 : 0;
                    $shown++;
                    $badge  += $o['on'] ? 1 : 0;
                    $items  .= '<li class="bcf-option' . ($isExtra ? ' bcf-extra' : '') . ($o['count'] === 0 ? ' is-empty' : '') . '"><label>'
                        . '<input type="checkbox" name="' . $e($def['key']) . '[]" value="' . $e((string) $slug) . '"' . ($o['on'] ? ' checked' : '') . ($o['count'] === 0 && !$o['on'] ? ' disabled' : '') . '>'
                        . '<span class="bcf-option-label">' . $e($o['label']) . '</span>'
                        . ($count ? '<span class="bcf-count">' . $o['count'] . '</span>' : '')
                        . '</label></li>';
                }
                if ($items === '') {
                    continue;
                }
                $body = '<ul class="bcf-options">' . $items . '</ul>';
                if ($extra > 0) {
                    $body .= '<button type="button" class="bcf-more" aria-expanded="false" data-more="' . $t('filters_label_more', 'Show more') . ' (' . $extra . ')" data-less="' . $t('filters_label_less', 'Show less') . '">'
                        . $t('filters_label_more', 'Show more') . ' (' . $extra . ')</button>';
                }
            }
            $open    = !$menus && (!$def['collapsed'] || $badge > 0);
            // menus above the products start closed; in the drawer of phones the script opens these as the side panel has them
            $openM   = $menus && (!$def['collapsed'] || $badge > 0);
            $groups .= '<details class="bcf-group bcf-group--' . $e($def['type']) . '" data-bcf-key="' . $e($def['key']) . '"' . ($open ? ' open' : '') . ($openM ? ' data-bcf-m-open' : '') . '>'
                . '<summary class="bcf-group-title">' . ($def['icon'] !== '' || $def['iconFile'] !== '' ? $this->plugin->iconHtml($def['icon'], $def['iconFile']) : '')
                . '<span class="bcf-group-name">' . $e($def['label']) . '</span>'
                . ($badge > 0 ? '<span class="bcf-badge">' . $badge . '</span>' : '') . '</summary>'
                . '<div class="bcf-group-body">' . $body . '</div></details>';
        }

        $sort = (string) Factory::getApplication()->getInput()->getString('sort-by', '');
        $show = $this->filters->text('filters_label_show', 'Show %d products');

        return '<div class="bcf-panel ' . $classes . '"' . $style . ' data-bcf-panel>'
            . '<div class="bcf-backdrop" data-bcf-close></div>'
            . '<form class="bcf-form" id="bcf-form" method="get" action="' . $e($this->base()) . '" data-bcf-form aria-label="' . $t('filters_title', 'Filters') . '"'
            // what the field filters found (field, type, products with a value): checking a site from outside
            . ($this->filters->diag ? ' data-bcf-diag="' . $e(implode(' | ', array_map(fn ($k, $v) => $k . ': ' . $v, array_keys($this->filters->diag), $this->filters->diag))) . '"' : '') . '>'
            // without SEF a GET form drops the query of its action: the parameters that route the page go as fields
            . implode('', array_map(fn ($k, $v) => '<input type="hidden" name="' . $e($k) . '" value="' . $e($v) . '">', array_keys($this->route()), $this->route()))
            . '<div class="bcf-head"><span class="bcf-title">' . $t('filters_title', 'Filters') . '</span>'
            . '<button type="button" class="bcf-close" data-bcf-close aria-label="' . $t('filters_label_close', 'Close') . '">'
            . '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button></div>'
            . '<div class="bcf-groups">' . $groups . '</div>'
            . '<div class="bcf-foot">'
            . '<button type="submit" class="bcf-apply">' . $t('filters_label_apply', 'Apply') . '</button>'
            . ($state ? '<a class="bcf-reset" href="' . $e($this->url($defs, [])) . '" data-bcf-link rel="nofollow">' . $t('filters_label_clear', 'Clear all') . '</a>' : '')
            . '<button type="button" class="bcf-show" data-bcf-close>' . $e(str_replace('%d', (string) $total, $show)) . '</button>'
            . '</div>'
            . ($sort !== '' && preg_match('/^[a-z-]+$/', $sort) ? '<input type="hidden" name="sort-by" value="' . $e($sort) . '">' : '')
            . '</form></div>';
    }

    /** The bar above the products: drawer button, number of products, chosen filters, "clear all". */
    private function bar(array $defs, array $facets, array $state, int $total, bool $drawer, string $tools = ''): string
    {
        $e      = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $chips  = '';
        $chosen = 0;
        foreach ($defs as $def) {
            $s = $state[$def['key']] ?? null;
            if (!$s) {
                continue;
            }
            if (isset($s['values'])) {
                foreach ($s['values'] as $value) {
                    $label = $facets[$def['key']]['options'][$value]['label'] ?? null;
                    if ($label === null) {
                        continue;
                    }
                    $rest = $state;
                    $rest[$def['key']]['values'] = array_values(array_diff($s['values'], [$value]));
                    if (!$rest[$def['key']]['values']) {
                        unset($rest[$def['key']]);
                    }
                    $chips .= $this->chip($def['type'] === 'sale' || $def['type'] === 'stock' ? $label : $def['label'] . ': ' . $label, $this->url($defs, $rest));
                    $chosen++;
                }
            } else {
                $unit = $def['type'] === 'price' ? trim((string) ($this->plugin->storeCurrency()->symbol ?? '')) : (Filters::UNITS[$def['dim']] ?? '');
                $show = fn (float $v) => $this->shortNumber($v);
                if ($def['type'] === 'param' && $def['dim'] === 'pa') {
                    [$unit, $show] = ['', fn (float $v) => $this->filters->formatValue('pa', $v)];
                }
                $text = $s['lo'] !== null && $s['hi'] !== null && abs($s['lo'] - $s['hi']) < 1e-9
                    ? $show($s['lo'])
                    : ($s['lo'] !== null ? $show($s['lo']) : '…') . ' – ' . ($s['hi'] !== null ? $show($s['hi']) : '…');
                $text .= $unit !== '' ? "\u{00A0}" . $unit : '';
                $rest = $state;
                unset($rest[$def['key']]);
                $chips .= $this->chip($def['label'] . ': ' . $text, $this->url($defs, $rest));
                $chosen++;
            }
        }

        $label = $this->filters->text('filters_label_results', '%d products');
        $out   = '<div class="bcf-bar" data-bcf-bar>' . (!$defs ? '' : '<button type="button" class="bcf-toggle" data-bcf-open aria-controls="bcf-form" aria-expanded="false"' . ($drawer ? '' : ' hidden') . '>'
            . '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path d="M4 6h16M7 12h10M10 18h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>'
            . '<span>' . $e($this->filters->text('filters_label_button', 'Filters')) . '</span>'
            . ($chosen ? '<span class="bcf-badge">' . $chosen . '</span>' : '') . '</button>');
        if ($state) {
            $out .= '<span class="bcf-total" role="status">' . $e(str_replace('%d', (string) $total, $label)) . '</span>'
                . $chips
                . '<a class="bcf-chip bcf-chip--clear" href="' . $e($this->url($defs, [])) . '" data-bcf-link rel="nofollow">' . $e($this->filters->text('filters_label_clear', 'Clear all')) . '</a>';
            if ($total === 0) {
                $out .= '<p class="bcf-none">' . $e($this->filters->text('filters_label_none', 'No products match the selected filters.')) . '</p>';
            }
        }

        return $out . $tools . '</div>';
    }

    private function chip(string $label, string $url): string
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

        return '<a class="bcf-chip" href="' . $e($url) . '" data-bcf-link rel="nofollow" aria-label="' . $e($this->filters->text('filters_label_remove', 'Remove') . ': ' . $label) . '">'
            . '<span>' . $e($label) . '</span><svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/></svg></a>';
    }

    /** "1000", "2.5k", "200G" (typed back in the same form). */
    /**
     * A number as short as it reads well (12.5k). $exact: the value of a field the visitor typed, sent again with the next change
     * of the filters, so it loses nothing (12.345 stays 12.345, 12345.6 is not written 12.346k).
     */
    private function shortNumber(float $v, bool $exact = false): string
    {
        $abs = abs($v);
        foreach ([[1e9, 'G'], [1e6, 'M'], [1e4, 'k']] as [$f, $p]) {
            if ($abs >= $f) {
                $d = $p === 'k' ? 1e3 : $f;
                if ($exact && abs(round($v / $d, 3) * $d - $v) > 1e-9 * $abs) {
                    break;
                }

                return rtrim(rtrim(number_format($v / $d, 3, '.', ''), '0'), '.') . $p;
            }
        }

        return rtrim(rtrim(number_format($v, $abs < 1 || $exact ? 6 : 2, '.', ''), '0'), '.');
    }

    // ---------------------------------------------------------------- the Gridbox element

    /** The content of the first <div class="… $class …"> inside $html replaced ($class: class names separated by |). */
    private function replaceInner(string $html, string $class, string $content): string
    {
        $names = implode('|', array_map(fn (string $name): string => preg_quote($name, '#'), explode('|', $class)));
        if (!preg_match('#<div\b[^>]*\sclass="(?:[^"]*\s)?(?:' . $names . ')[\s"][^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE)) {
            return $html;
        }
        $start = $m[0][1];
        $end   = self::elementEnd($html, $start);
        if ($end === null) {
            return $html;
        }
        $open = $m[0][1] + strlen($m[0][0]);

        return substr($html, 0, $open) . $content . '</div>' . substr($html, $end);
    }

    /** The sorting menu keeps the filters: its address gets them before "sort-by=". */
    private function sortingUrl(string $html, string $query): string
    {
        if ($query === '') {
            return $html;
        }

        return preg_replace_callback('#(<select\b[^>]*\bclass="(?:blog-posts-sorting|ba-content-sorting)"[^>]*\bdata-url=")([^"]*)(")#i', function ($m) use ($query) {
            $url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
            if (!str_ends_with($url, 'sort-by=')) {
                return $m[0];
            }
            $base = substr($url, 0, -strlen('sort-by='));
            $url  = $base . $query . '&sort-by=';

            return $m[1] . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . $m[3];
        }, $html) ?? $html;
    }

    /** Offset right after the </div> closing the <div> that starts at $start (div nesting counted). */
    public static function elementEnd(string $html, int $start): ?int
    {
        $depth  = 0;
        $offset = $start;
        while (preg_match('#<(/?)div\b[^>]*>#i', $html, $tag, PREG_OFFSET_CAPTURE, $offset)) {
            $depth += $tag[1][0] === '/' ? -1 : 1;
            $offset = $tag[0][1] + strlen($tag[0][0]);
            if ($depth === 0) {
                return $offset;
            }
        }

        return null;
    }
}
