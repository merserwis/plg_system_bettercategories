<?php

/**
 * @package     Merserwis.Plugin
 * @subpackage  System.bettercategories
 *
 * The Gridbox product list (element "blog posts" of a store category page) rendered again for the
 * products a filter lets through, with Gridbox's own helpers and templates: the same cards, sorting,
 * page size and pagination type as the element, only the product set is smaller. Gridbox 2: the
 * helpers of GridboxHelper and its layout files; Gridbox 3: its CategoryList plugin (2.0.0).
 */

namespace Merserwis\Plugin\System\BetterCategories\Filter;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

final class GridboxList
{
    private const HELPER = '\\Balbooa\\Component\\Gridbox\\Site\\Helper\\GridboxHelper';

    /** Gridbox 3: the renderer of the product list element and its pagination. */
    private const LIST3       = '\\Balbooa\\Component\\Gridbox\\Site\\Helper\\Html\\Plugins\\CategoryList';
    private const PAGINATION3 = '\\Balbooa\\Component\\Gridbox\\Site\\Helper\\Html\\Plugins\\CategoryList\\PaginationHelper';

    /**
     * The opening tag of the product list element: class of Gridbox 2 (ba-item-blog-posts) or of
     * Gridbox 3 (ba-item-category-list). Gridbox 3 converts the markup of pages saved in Gridbox 2 at
     * every render, so a page holds the class of the Gridbox installed.
     */
    public const LIST_TAG = '#<div\b[^>]*\sclass="(?:[^"]*\s)?ba-item-(?:blog-posts|category-list)[\s"][^>]*>#i';

    /** Orders an element may be set to in Gridbox (anything else from the address is not used). */
    private const ORDERS = ['created', 'hits', 'title', 'order_list', 'random', 'id', 'price-low-high', 'price-high-low',
        'newest', 'popular', 'highest-rated', 'most-reviewed', 'event-date'];

    public static function available(): bool
    {
        return self::gridbox2() || self::gridbox3();
    }

    /** The list can be rendered with Gridbox 2's helpers (checked by what exists, not by a version number). */
    private static function gridbox2(): bool
    {
        $helper = self::HELPER;

        return class_exists($helper) && method_exists($helper, 'getBlogPostsQuery') && method_exists($helper, 'getRecentPostsHTML');
    }

    /** The list can be rendered with Gridbox 3's CategoryList plugin. */
    private static function gridbox3(): bool
    {
        $list = self::LIST3;

        return class_exists($list) && class_exists(self::PAGINATION3) && method_exists($list, 'getBlogPostsQuery')
            && method_exists($list, 'getSortingList') && method_exists($list, 'setSettings') && method_exists($list, 'buildContentList')
            && method_exists($list, 'boot');
    }

    /**
     * Settings of the product list element and where they were found: the layout of the store app,
     * a Gridbox global item (#__gridbox_library), the element Gridbox rendered last, or the default
     * layout of the app type (then the page size is the number of products Gridbox showed).
     *
     * @return array{0: object|null, 1: string} settings, source
     */
    public static function elementConfig(int $appId, string $elementId, string $elementHtml = ''): array
    {
        $db   = Factory::getContainer()->get(DatabaseInterface::class);
        $type = '';
        try {
            $query = $db->createQuery()
                ->select($db->quoteName(['app_items', 'type']))
                ->from($db->quoteName('#__gridbox_app'))
                ->where($db->quoteName('id') . ' = ' . $appId);
            $row  = $db->setQuery($query)->loadObject();
            $type = preg_match('/^[a-z_-]+$/', (string) ($row->type ?? '')) ? (string) $row->type : '';
            $item = self::itemOf((string) ($row->app_items ?? ''), $elementId);
            if ($item) {
                return [$item, 'app'];
            }
        } catch (\Throwable $e) {
        }

        // a global item ("[global item=…]" in the layout) keeps its elements in the library
        try {
            $query = $db->createQuery()
                ->select($db->quoteName('item'))
                ->from($db->quoteName('#__gridbox_library'))
                ->where($db->quoteName('global_item') . ' <> ' . $db->quote(''))
                ->where($db->quoteName('item') . ' LIKE ' . $db->quote('%' . $db->escape('"' . $elementId . '"', true) . '%', false));
            foreach ($db->setQuery($query)->loadColumn() ?: [] as $json) {
                $library = json_decode((string) $json);
                $item    = self::itemOf(json_encode($library->items ?? null), $elementId);
                if ($item) {
                    return [$item, 'global item'];
                }
            }
        } catch (\Throwable $e) {
        }

        $helper = self::HELPER;
        if (class_exists($helper) && is_object($helper::$editItem ?? null) && ($helper::$editItem->type ?? '') === 'blog-posts') {
            return [$helper::$editItem, 'last element'];
        }

        // the default layout of the app type (Gridbox itself uses it while the app has none)
        $file = $type !== '' ? JPATH_ROOT . '/components/com_gridbox/tmpl/layout/apps/' . $type . '/app.json' : '';
        $all  = $file !== '' && is_file($file) ? json_decode((string) file_get_contents($file)) : null;
        $item = self::itemOf(json_encode($all), $elementId);
        if (!$item && is_object($all)) {
            foreach ($all as $candidate) {
                if (is_object($candidate) && ($candidate->type ?? '') === 'blog-posts') {
                    $item = $candidate;
                    break;
                }
            }
        }
        if ($item) {
            $item  = clone $item;
            // the cards shown (Gridbox 2 / 3), when the list has more pages
            $shown = preg_match_all('/<div\b[^>]*\sclass="(?:ba-blog-post|ba-content-wrapper)[\s"]/i', $elementHtml);
            if ($shown > 0 && (str_contains($elementHtml, 'ba-blog-posts-pagination')
                || preg_match('#\sclass="(?:[^"]*\s)?ba-content-pagination(?:\s[^"]*)?"[^>]*>\s*<#i', $elementHtml))) {
                $item->limit = $shown;
            }

            return [$item, 'default layout'];
        }

        return [null, 'not found'];
    }

    private static function itemOf(string $json, string $elementId): ?object
    {
        $items = $json !== '' ? json_decode($json) : null;
        $item  = is_object($items) ? ($items->{$elementId} ?? null) : null;

        return is_object($item) && ($item->type ?? 'blog-posts') === 'blog-posts' ? $item : null;
    }

    /**
     * Cards, pagination and the number of products of the filtered list.
     *
     * @param  int[]   $ids     products let through (already visible ones)
     * @param  string  $filter  query string of the filters ("f-a=x&f-b=1..5"), kept in the pagination links
     *
     * @return array{posts: string, pagination: string, count: int}
     */
    public static function render(int $appId, int $categoryId, object $item, array $ids, string $filter, int $all = 0): array
    {
        if (!self::gridbox2()) {
            return self::render3($appId, $categoryId, $item, $ids, $filter, $all);
        }
        $helper = self::HELPER;
        $app    = Factory::getApplication();
        $input  = $app->getInput();
        $db     = Factory::getContainer()->get(DatabaseInterface::class);

        $page       = max(1, $input->getInt('page', 1));
        $max        = (int) ($item->maximum ?? 50);
        $limit      = max(1, (int) ($item->limit ?? 12));
        $pagination = preg_replace('/[^a-z-]/', '', (string) ($item->pagination ?? ''));
        $default    = (string) ($item->order ?? 'created');
        $default    = in_array($default, self::ORDERS, true) ? $default : 'created';
        $order      = (string) $input->getString('sort-by', '');
        // only orders Gridbox offers in the sorting menu (with "default" when the element is set to it):
        // the order goes into SQL
        $offered = $helper::getBlogPostsSortingList($default === 'order_list');
        $order   = isset($offered[$order]) ? $order : $default;
        // the list GridboxHelper::getBlogPosts itself decides with: "order_list" is not in it, so it
        // becomes "p.order_list ASC" (a bare order_list is ambiguous: categories have one too)
        $sortList = $helper::getBlogPostsSortingList();

        if (!$ids) {
            return ['posts' => $helper::getEmptyList(), 'pagination' => '', 'count' => 0];
        }
        $idList = implode(',', array_map('intval', $ids));
        // a page past the last one is empty, as with Gridbox's own pages (a page cache or MerTools answers it 404): with "load
        // more" every page holds the ones before it, so ?page=100000 would otherwise render every product in one request
        if ($all <= 0 && $page > max(1, (int) ceil(\count($ids) / $limit))) {
            return ['posts' => $helper::getEmptyList(), 'pagination' => '', 'count' => \count($ids)];
        }

        // as GridboxHelper::getBlogPosts; "show all": every product (up to $all) on one page
        $start = ($page - 1) * $limit;
        $rows  = $limit;
        if ($all > 0) {
            $start = 0;
            $rows  = $all;
        } elseif ($pagination !== '') {
            $rows  = $start + $limit;
            $start = 0;
        }
        $query = $db->createQuery()
            ->select('DISTINCT p.id, p.title, p.intro_text, p.created, p.hits, p.intro_image, p.page_category,
                p.app_id, p.meta_title, c.title as category, a.title as blog, a.type');
        $query = $helper::getBlogPostsQuery($query, $appId, $categoryId, self::orderBy($order, $categoryId, $sortList));
        $query->where('p.id IN (' . $idList . ')');
        $pages = $db->setQuery($query, $start, $rows)->loadObjectList() ?: [];

        $count = $db->createQuery()->select('COUNT(DISTINCT(p.id))');
        $count = $helper::getBlogPostsQuery($count, $appId, $categoryId);
        $count->where('p.id IN (' . $idList . ')');
        $total = (int) $db->setQuery($count)->loadResult();

        $out = '';
        include JPATH_ROOT . '/components/com_gridbox/tmpl/layout/blog-posts.php';
        /** @var string $out */
        $saved             = $helper::$editItem;
        $helper::$editItem = $item;
        $posts             = '';
        try {
            foreach ($pages as $row) {
                $posts .= $helper::getRecentPostsHTML($row, $out, $max);
            }
        } finally {
            $helper::$editItem = $saved;
        }
        if ($posts === '') {
            $posts = $helper::getEmptyList();
        }

        $url = $helper::getGridboxCategoryLinks($categoryId, $appId) . ($filter !== '' ? '&' . $filter : '');
        if (isset($offered[(string) $input->getString('sort-by', '')])) {
            $url .= '&sort-by=' . $order;
        }

        return ['posts' => $posts, 'pagination' => $all > 0 ? '' : self::pagination($url, $page - 1, $limit, $total, $pagination), 'count' => $total];
    }

    /** Gridbox's pagination (GridboxHelper::getBlogPagination) for a given number of products. */
    /**
     * Gridbox 3 (CategoryList::apply / getItems): the same query, cards and pagination as its element,
     * for the given products only.
     */
    private static function render3(int $appId, int $categoryId, object $item, array $ids, string $filter, int $all): array
    {
        $list = self::LIST3;
        if (!is_object($item->desktop ?? null)) {
            // Gridbox 3 renders the cards from these settings; without them the page stays as Gridbox made it
            throw new \RuntimeException('Filters: settings of the product list element have no "desktop" part (app ' . $appId . ')');
        }
        $input = Factory::getApplication()->getInput();
        $db    = Factory::getContainer()->get(DatabaseInterface::class);

        $page       = max(1, $input->getInt('page', 1));
        $max        = (int) ($item->maximum ?? 50);
        $limit      = max(1, (int) ($item->limit ?? 12));
        $pagination = preg_replace('/[^a-z-]/', '', (string) ($item->pagination ?? ''));
        $default    = (string) ($item->order ?? 'created');
        $default    = in_array($default, self::ORDERS, true) ? $default : 'created';
        $sortList   = $list::getSortingList();
        $chosen     = (string) $input->getString('sort-by', '');
        $order      = isset($sortList[$chosen]) ? $chosen : $default;
        $idList     = implode(',', array_map('intval', $ids));

        if (!$ids || ($all <= 0 && $page > max(1, (int) ceil(\count($ids) / $limit)))) {
            return ['posts' => '', 'pagination' => '', 'count' => \count($ids)];
        }
        $start = ($page - 1) * $limit;
        $rows  = $limit;
        if ($all > 0) {
            $start = 0;
            $rows  = $all;
        } elseif ($pagination !== '') {
            $rows  = $start + $limit;
            $start = 0;
        }

        $query = $list::getBlogPostsQuery($appId, $categoryId, self::orderBy($order, $categoryId, $sortList))
            ->select('DISTINCT p.id, p.title, p.intro_text, p.created, p.hits, p.intro_image, p.page_category,
                p.app_id, p.meta_title, c.title as category, a.title as blog, a.type')
            ->where('p.id IN (' . $idList . ')');
        $pages = $db->setQuery($query, $start, $rows)->loadObjectList() ?: [];

        $count = $list::getBlogPostsQuery($appId, $categoryId)->select('COUNT(DISTINCT(p.id))')->where('p.id IN (' . $idList . ')');
        $total = (int) $db->setQuery($count)->loadResult();

        // a no-op when Gridbox already rendered its list in this request; else "not the editor"
        $list::boot('blog');
        // shortcut: the element settings stay set to this list afterwards (Gridbox keeps them in a protected static), as after its own last list
        $list::setSettings($item);
        $posts = $list::buildContentList($pages, $max);

        $html = '';
        if ($all <= 0) {
            $helper = self::HELPER;
            $url    = $helper::getGridboxCategoryLinks($categoryId, $appId) . ($filter !== '' ? '&' . $filter : '');
            if (isset($sortList[$chosen])) {
                $url .= '&sort-by=' . $order;
            }
            $paging = self::PAGINATION3;
            $html   = (new $paging($url, $list::getBlogPostsQuery($appId, $categoryId)->where('p.id IN (' . $idList . ')'), $page - 1, $limit, $pagination))->build();
        }

        return ['posts' => $posts, 'pagination' => $html, 'count' => $total];
    }

    /** The ORDER BY of a sorting choice, as Gridbox builds it (2: GridboxHelper::getBlogPosts, 3: CategoryList::getItems). */
    private static function orderBy(string $order, int $categoryId, array $sortList): string
    {
        $orderBy = $order;
        if (isset($sortList[$orderBy]) || in_array($orderBy, ['event-date', 'title ASC', 'title DESC'], true)) {
            $dir = '';
        } elseif ($orderBy === 'order_list') {
            $dir = ' ASC';
            if ($categoryId === 0) {
                $orderBy = 'root_order_list';
            }
        } else {
            $dir = ' DESC';
        }
        if ($orderBy === 'random') {
            $orderBy = 'RAND()';
        } elseif (!isset($sortList[$orderBy]) && $orderBy !== 'event-date') {
            $orderBy = 'p.' . $orderBy;
        }

        return $orderBy . $dir;
    }

    private static function pagination(string $url, int $active, int $limit, int $count, string $type): string
    {
        if ($count === 0) {
            return '';
        }
        $pages = (int) ceil($count / max(1, $limit));
        if ($pages <= 1) {
            return '';
        }
        $start = 0;
        $max   = $pages;
        if ($active > 2 && $pages > 4) {
            $start = $active - 2;
        }
        if ($pages > 4 && ($pages - $active) < 3) {
            $start = $pages - 5;
        }
        if ($pages > $active + 2) {
            $max = $active + 3;
            if ($pages > 3 && $active < 2) {
                $max = 4;
            }
            if ($pages > 4 && $active < 2) {
                $max = 5;
            }
        }
        $app = Factory::getApplication();
        $out = '';
        include JPATH_ROOT . '/components/com_gridbox/tmpl/layout/blog-posts-pagination.php';

        return (string) $out;
    }
}
