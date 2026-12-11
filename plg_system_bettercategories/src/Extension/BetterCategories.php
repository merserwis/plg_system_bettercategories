<?php

/**
 * @package     Merserwis.Plugin
 * @subpackage  System.bettercategories
 *
 * Gridbox store category pages list products from the whole category subtree, so a parent
 * category shows products instead of letting the visitor pick a subcategory first. This plugin
 * adds the subcategories of the current category (with product counts) to the page, as text links
 * or tiles. The product list, filters and search are left to Gridbox.
 */

namespace Merserwis\Plugin\System\BetterCategories\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Associations;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Registry\Registry;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;
use Merserwis\Plugin\System\BetterCategories\Description\Description;
use Merserwis\Plugin\System\BetterCategories\Filter\GridboxList;
use Merserwis\Plugin\System\BetterCategories\Filter\Page;
use Merserwis\Plugin\System\BetterCategories\Filter\Stats;
use Merserwis\Plugin\System\BetterCategories\Icon\Icons;
use Merserwis\Plugin\System\BetterCategories\Menu\MegaMenu;

final class BetterCategories extends CMSPlugin implements SubscriberInterface
{
    private const POSITIONS  = ['before_products', 'after_products', 'after_intro', 'page_top', 'before_item', 'after_item'];
    private const STYLES     = ['below', 'overlay', 'cover', 'card'];
    private const SHAPES     = ['rect', 'rounded', 'circle'];
    private const RATIOS     = ['1-1' => '1 / 1', '4-3' => '4 / 3', '3-2' => '3 / 2', '16-9' => '16 / 9', '3-4' => '3 / 4'];
    private const HOVERS     = ['none', 'zoom', 'zoom_out', 'lift', 'shine', 'grayscale', 'tint_reveal', 'tint_show', 'tilt', 'ring'];
    private const DIRECTIONS = ['rows', 'columns', 'scroll', 'inline'];
    private const VERSION    = '2.0.0';

    /** Version of the administrator scripts and styles (cache busting together with the file time). */
    public const ASSET_VERSION = self::VERSION;
    private const SUB_MODES  = ['none', 'below', 'drawer', 'side', 'flip', 'tooltip'];
    private const CACHE_GROUP = 'plg_system_bettercategories';

    /** Log file of the plugin, in Joomla's log folder. */
    public const LOG_FILE = 'plg_system_bettercategories.php';

    /** @var int[]|null */
    private ?array $hidden = null;

    /** @var array<int, object>|null site menu items of com_gridbox */
    private ?array $gridboxMenu = null;

    /** Administrator live preview: links become "#", image URLs absolute. */
    private bool $preview = false;

    /** @var int[]|null view levels of the current user (memoised per request) */
    private ?array $levels = null;

    /** Stored in the cache in place of an empty result, so leaf categories skip rendering too. */
    private const CACHE_EMPTY = "\0empty";

    /** Placeholder of scheme://host:port in cached renderings. */
    private const CACHE_HOST = "\0host";

    /** Thumbnails folder (under the site root) and the time one request may spend creating them. */
    private const THUMB_DIR    = 'media/plg_system_bettercategories/thumbs';

    /** Settings that belong to one site (store IDs, category IDs, element IDs, filters of its fields): kept by a "styles only" import and, on request, by a reset. */
    private const SITE_KEYS = ['app_ids', 'item_id', 'category_images', 'filters_list', 'filters_item_id', 'desc_item_id'];

    /** Seconds one request may spend creating thumbnails (the administrator "generate" action allows more). */
    private float $thumbBudget = 1.5;

    /** Seconds spent creating thumbnails in this request. */
    private float $thumbTime = 0.0;

    /** A thumbnail was left for later (time budget): the block is not cached, the next visit finishes it. */
    private bool $incomplete = false;

    /** Thumbnails written in this request (the warm-up empties the cache of the lists only when it made some). */
    private int $thumbsMade = 0;

    /** The language of the content read by the warm-up (the site's default; the console and the administrator have their own). */
    private ?string $warmLanguage = null;

    /** The routine of Joomla's Scheduler (1.10.0). */
    public const TASK_WARMUP = 'bettercategories.warmup';

    /** The page already carries breadcrumb structured data (the "automatic" breadcrumb setting adds none). */
    private bool $pageCrumbs = false;

    /** @var array<int, string> store app titles */
    private array $appTitles = [];

    /** Rendering for the module: no structured data, no hidden products, images load lazily. */
    private bool $moduleMode = false;

    /** @var object|null|false store currency (false = not read yet) */
    private $currency = false;

    /** @var bool|null Gridbox 3 or later (null = not read yet), see gridbox3() */
    private $gridbox3 = null;

    /** @var array|null active store sales of this request */
    private ?array $sales = null;

    /** @var Registry|null|false settings saved in the database (false = not read yet) */
    private $saved = false;

    /** @var array<int, string> scheduleStamp() of each app in this request */
    private array $stamps = [];

    /** @var array<int, int>|null parent of every Gridbox category */
    private ?array $parents = null;

    public static function getSubscribedEvents(): array
    {
        return [
            // after Gridbox's own onAfterRender (lazy loading, minifying): the block is inserted as built
            'onAfterRender'            => ['onAfterRender', Priority::MIN],
            'onAfterRespond'           => 'onAfterRespond',
            'onAfterRoute'             => 'onAfterRoute',
            'onAjaxBettercategories'   => 'onAjax',
            'onExtensionAfterSave'     => 'onExtensionAfterSave',
            'onBetterCategoriesModule' => 'onModule',
            // 1.11.0: the statistics of the filters in Better Search's e-mail report
            'onBetterSearchReport'     => 'onBetterSearchReport',
            // Gridbox's own event at the start of its page processing: the filtered product list is
            // in place before Gridbox adds lazy loading and adaptive images to it
            'onBeforeRenderGridbox'    => 'onBeforeRenderGridbox',
            // 1.10.0: the warm-up as a task of Joomla's Scheduler and as a command of the console (cli/joomla.php)
            'onTaskOptionsList'        => 'onTaskOptionsList',
            'onExecuteTask'            => 'onExecuteTask',
            \Joomla\Application\ApplicationEvents::BEFORE_EXECUTE => 'onBeforeExecute',
        ];
    }

    /**
     * The settings are on the pages of Better Categories (Components → Better Categories for Gridbox): opening the
     * plugin in Joomla's plugin manager goes to its control panel. Not inside a modal window, and not when the
     * component is missing or off, or the administrator may edit plugins but not open the component: then the
     * plugin's own form, which holds every setting, opens as before.
     */
    public function onAfterRoute(): void
    {
        $app = $this->getApplication();
        if (!$app->isClient('administrator')) {
            return;
        }
        $input = $app->getInput();
        if ($input->getCmd('option') !== 'com_plugins' || $input->getMethod() !== 'GET' || $input->getCmd('tmpl') === 'component'
            || !($input->getCmd('task') === 'plugin.edit' || ($input->getCmd('view') === 'plugin' && $input->getCmd('layout') === 'edit'))) {
            return;
        }
        $own = PluginHelper::getPlugin('system', 'bettercategories');
        if (!\is_object($own) || (int) ($own->id ?? 0) !== $input->getInt('extension_id') || !ComponentHelper::isEnabled('com_bettercategories')) {
            return;
        }
        $user = $app->getIdentity();
        if (!$user || !$user->authorise('core.manage', 'com_bettercategories') || !$user->authorise('core.manage', 'com_plugins')) {
            return;
        }
        $app->redirect(Route::_('index.php?option=com_bettercategories', false));
    }

    public function onAfterRender(): void
    {
        $app = $this->getApplication();
        if (!$app->isClient('site') || $app->getDocument()->getType() !== 'html') {
            return;
        }

        $input = $app->getInput();
        if ($input->getCmd('tmpl') === 'component') {
            return;
        }
        $this->renderPage($app, $input);
        // the scripts of what was put in the page (and of the module, rendered earlier): one file
        $this->addSiteScript($app);
    }

    /**
     * media/plg_system_bettercategories/js/site.js (1.10.0, before: a script in the page after each block): the
     * subcategory panels, the tile names, the sibling bar, the folded description and the rows of Gridbox's
     * Categories element. Added once, deferred, where the page holds one of them.
     */
    private function addSiteScript($app): void
    {
        $this->addMenuScript($app);
        $body = $app->getBody();
        if (str_contains($body, 'plg_system_bettercategories/js/site.js') || !preg_match('/class="bettercategories[\s"]|class="bettercategories-desc[\s"]|id="bettercategories-rows"/', $body)) {
            return;
        }
        $end = strripos($body, '</body>');
        if ($end !== false) {
            $app->setBody(substr($body, 0, $end) . $this->siteScriptTag(false) . substr($body, $end));
        }
    }

    /** 1.11.0: media/plg_system_bettercategories/js/menu.js where the page holds a store menu (deferred, once). */
    private function addMenuScript($app): void
    {
        $body = $app->getBody();
        if (!str_contains($body, '<nav id="bettercategories-menu-') || str_contains($body, 'plg_system_bettercategories/js/menu.js')) {
            return;
        }
        $file = 'media/plg_system_bettercategories/js/menu.js';
        $tag  = '<script src="' . htmlspecialchars(Uri::root(true) . '/' . $file . '?' . self::ASSET_VERSION . '.' . (int) @filemtime(JPATH_ROOT . '/' . $file), ENT_QUOTES, 'UTF-8') . '" defer></script>';
        $end  = strripos($body, '</body>');
        if ($end !== false) {
            $app->setBody(substr($body, 0, $end) . $tag . substr($body, $end));
        }
    }

    /** The tag of site.js; in the preview (an iframe written by the administrator page) with the whole address and run at once. */
    public function siteScriptTag(bool $preview): string
    {
        $file = 'media/plg_system_bettercategories/js/site.js';
        $src  = ($preview ? rtrim(Uri::root(), '/') : Uri::root(true)) . '/' . $file . '?' . self::ASSET_VERSION . '.' . (int) @filemtime(JPATH_ROOT . '/' . $file);

        return '<script src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '"' . ($preview ? '' : ' defer') . '></script>';
    }

    /** What the plugin puts into a store page (see onAfterRender()). */
    private function renderPage($app, $input): void
    {
        // Use the settings saved in the database, not the ones handed to the plugin at start-up: some
        // sites (device-specific extensions/caches) pass phones an older copy of plugin parameters.
        $this->params = $this->savedParams() ?? $this->params;
        // Gridbox's Categories element can be on any page
        if ((int) $this->params->get('gb_categories_rows', 0)) {
            $this->categoryRows($app);
        }
        if ($input->getCmd('option') !== 'com_gridbox' || $input->getCmd('view') !== 'blog') {
            return;
        }

        $this->alignProductCards($app, $input);
        // a filtered list is never hidden under the subcategories
        if ($this->params->get('filters_enabled', 0) && $this->params->get('hide_products', 0) && Page::hasFilters($input)) {
            $this->params = clone $this->params;
            $this->params->set('hide_products', 0);
        }

        // Search, filters, tag and author listings stay as Gridbox renders them (but for the placeholder
        // of a description block moved out of the header).
        foreach (['search', 'query', 'tag', 'author'] as $key) {
            if (trim((string) $input->get($key, '', 'raw')) !== '') {
                if (Description::enabled($this->params)) {
                    $body = $app->getBody();
                    $new  = Description::clearPlaceholders($body);
                    if ($new !== $body) {
                        $app->setBody($new);
                    }
                }

                return;
            }
        }

        $appId      = $input->getInt('app', 0);
        $categoryId = $input->getInt('id', 0);
        if ($appId <= 0 || !ComponentHelper::isEnabled('com_gridbox') || !$this->isEnabledApp($appId)) {
            return;
        }
        // an id of no category of this app renders nothing and must not get a cache entry of its own
        if ($categoryId > 0 && !$this->categoryInApp($categoryId, $appId)) {
            return;
        }

        $body  = $app->getBody();
        $after = $body;
        $desc  = $lead = $head = '';
        if (Description::enabled($this->params)) {
            try {
                $description = new Description($this, $this->params);
                $firstOnly   = (bool) (int) $this->params->get('desc_first_page', 1);
                [$after, $desc, $lead, $head] = $description->prepare($body, $appId, $categoryId, !$firstOnly || $input->getInt('page', 1) <= 1);
            } catch (\Throwable $e) {
                $this->logError($e);
                $after = $body;
                $desc  = $lead = $head = '';
            }
        }

        $sub = $this->insertSubcategories($after, $input, $appId, $categoryId);
        if ($sub !== null) {
            [$after, $subStart, $subEnd] = $sub;
        }
        // the places are found in the same page, then filled from the last one: at the same place as the
        // subcategories a description comes first, and the lead before the rest of the description
        $inserts = [];
        if ($desc !== '') {
            // a place missing from the page: above the products, else under the category header or at the top
            $inserts[] = [$this->findInsertPosition($after, $description->position(), $description->itemId())
                ?? $this->findInsertPosition($after, 'after_intro', '') ?? $this->findInsertPosition($after, 'page_top', ''), 1, $desc];
        }
        if ($lead !== '') {
            $inserts[] = [$this->findInsertPosition($after, $description->leadPosition(), '') ?? $this->findInsertPosition($after, 'page_top', ''), 0, $lead];
        }
        foreach ($inserts as $k => [$pos]) {
            if ($pos !== null && $sub !== null && ($pos === $subStart || $pos === $subEnd)) {
                $inserts[$k][0] = $subStart;
            }
        }
        usort($inserts, fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        foreach ($inserts as [$pos, , $html]) {
            if ($pos !== null) {
                $after = substr($after, 0, $pos) . $html . substr($after, $pos);
            }
        }
        if ($head !== '' && ($end = stripos($after, '</head>')) !== false) {
            $after = substr($after, 0, $end) . $head . substr($after, $end);
        }
        if ((int) $this->params->get('schema_products', 1)) {
            try {
                $after = $this->productListSchema($after, $input, $appId, $categoryId);
            } catch (\Throwable $e) {
                $this->logError($e);
            }
        }
        if ($after !== $body) {
            $app->setBody($after);
        }
    }

    /**
     * The list of subcategories put into the page.
     *
     * @return array{0: string, 1: int, 2: int}|null the page, where the list starts and ends; null when it is not added
     */
    private function insertSubcategories(string $body, $input, int $appId, int $categoryId): ?array
    {
        if ($this->params->get('first_page_only', 1) && $input->getInt('page', 1) > 1) {
            return null;
        }
        $pos = $this->findInsertPosition($body, (string) $this->params->get('position', 'before_products'), (string) $this->params->get('item_id', ''));
        if ($pos === null) {
            return null;
        }

        $this->pageCrumbs = stripos($body, 'BreadcrumbList') !== false;

        $config = substr(md5(json_encode($this->params->toArray())), 0, 8);

        try {
            $minutes = max(0, min(1440, (int) $this->params->get('cache_time', 15)));
            if ($minutes > 0) {
                // no device in the key: the same HTML serves every device (1.10.0)
                $key = $this->cacheKey([$config, $appId, $categoryId, (int) $this->pageCrumbs, $this->scheduleStamp($appId)]);
                [$html] = $this->cached($key, $minutes, fn () => $this->render($appId, $categoryId));
            } else {
                $html = $this->render($appId, $categoryId);
            }
        } catch (\Throwable $e) {
            $this->logError($e);

            return null;
        }
        if ($html === '') {
            return null;
        }

        return [substr($body, 0, $pos) . $html . substr($body, $pos), $pos, $pos + strlen($html)];
    }

    /**
     * Gridbox's Categories element (setting, off by default): a category with subcategories opens and
     * closes them with a click on its whole row instead of opening its page; the row is highlighted
     * on hover. Its link is taken off and the row gets the class Gridbox's own script opens and closes
     * on (collapse-categories-list; Gridbox 3: a click on the row presses its arrow button). Taken over
     * from MerTools 1.3 (which had it from the Omnibus plugin).
     */
    private function categoryRows($app): void
    {
        $body = $app->getBody();
        $end  = strripos($body, '</body>');
        if ($end === false || (!str_contains($body, 'ba-app-sub-category') && !str_contains($body, 'ba-content-category-item'))
            || str_contains($body, 'id="bettercategories-rows"')) {
            return;
        }
        // the rows themselves are changed by site.js (only in a Categories element set to fold)
        $html = '<style id="bettercategories-rows">.ba-app-sub-category.collapse-categories-list:hover i,.ba-app-sub-category.collapse-categories-list:hover a{color:var(--accent,var(--primary))!important}.ba-app-sub-category.collapse-categories-list{cursor:pointer}'
            // Gridbox 3: the rows of a folding Categories element with a button of their own
            . '.ba-categories-collapsible .ba-content-category-item:has(>.ba-category-btn):hover>:is(a,.ba-category-btn){color:var(--accent,var(--primary))!important}'
            . '.ba-categories-collapsible .ba-content-category-item:has(>.ba-category-btn){cursor:pointer}</style>';
        $app->setBody(substr($body, 0, $end) . $html . substr($body, $end));
    }

    /**
     * Product cards in even rows (setting, on by default): with Gridbox's Masonry layout every card of
     * a product list goes right under the one above it, so a shorter title or description moves the
     * whole column up and the rows do not line up. Here the cards of a row start together, are as
     * tall as the tallest one, and the price with the buttons sits at the bottom of each card — the
     * same in every row. Applies to the product list (.ba-item-blog-posts, Gridbox 3 .ba-item-category-list) of the store pages of the
     * apps this plugin works on, also on the next pages of a list; Gridbox's files are not changed.
     */
    private function alignProductCards($app, $input): void
    {
        if (!(int) $this->params->get('product_cards_align', 1)) {
            return;
        }
        $appId = $input->getInt('app', 0);
        if ($appId <= 0 || !$this->isEnabledApp($appId)) {
            return;
        }
        $body = $app->getBody();
        $head = stripos($body, '</head>');
        if ($head === false || !preg_match(GridboxList::LIST_TAG, $body) || str_contains($body, 'id="bettercategories-cards"')) {
            return;
        }
        $app->setBody(substr($body, 0, $head) . '<style id="bettercategories-cards">' . self::CARDS_CSS . '</style>' . substr($body, $head));
    }

    /** The product list hidden under the subcategories (Gridbox 2 / Gridbox 3 class). */
    private const HIDE_LIST_CSS = '.ba-item-blog-posts,.ba-item-category-list{display:none!important}';

    /** see alignProductCards(): Masonry rows made even, the description takes the free space so the price ends at the bottom */
    private const CARDS_CSS = '.ba-item-blog-posts .ba-blog-posts-wrapper.ba-masonry-layout{grid-auto-rows:auto!important;align-items:stretch!important}.ba-item-blog-posts .ba-blog-posts-wrapper.ba-masonry-layout>.ba-blog-post,.ba-item-blog-posts .ba-blog-posts-wrapper.ba-grid-layout>.ba-blog-post{grid-row-end:auto!important;display:flex!important;flex-direction:column;height:auto!important}.ba-item-blog-posts .ba-blog-posts-wrapper>.ba-blog-post>.ba-blog-post-content{flex:1 1 auto;display:flex;flex-direction:column}.ba-item-blog-posts .ba-blog-posts-wrapper>.ba-blog-post>.ba-blog-post-content>.ba-blog-post-intro-wrapper{flex-grow:1}.ba-item-blog-posts .ba-blog-posts-wrapper>.ba-blog-post>.ba-blog-post-content:not(:has(>.ba-blog-post-intro-wrapper))>.ba-blog-post-add-to-cart-wrapper{margin-top:auto!important}'
        // Gridbox 3 (the same Masonry of row spans; the caption is already a column): the description takes the free
        // space, else the first of price, options and buttons goes to the bottom
        . '.ba-item-category-list .ba-content-list.ba-layout-masonry{grid-auto-rows:auto!important;align-items:stretch!important}'
        . '.ba-item-category-list .ba-content-list:is(.ba-layout-masonry,.ba-layout-grid)>.ba-content-wrapper{grid-row-end:auto!important;display:flex!important;flex-direction:column;height:auto!important}'
        . '.ba-item-category-list .ba-content-list>.ba-content-wrapper>.ba-content-caption{flex:1 1 auto}'
        . '.ba-item-category-list .ba-content-list>.ba-content-wrapper>.ba-content-caption>.ba-content-description{flex-grow:1}'
        . '.ba-item-category-list .ba-content-list>.ba-content-wrapper>.ba-content-caption:not(:has(>.ba-content-description))>:is(.ba-content-price-wrapper,.ba-content-options-wrapper,.ba-content-btn):not(:is(.ba-content-price-wrapper,.ba-content-options-wrapper,.ba-content-btn)~*){margin-top:auto!important}';

    /**
     * Product filters (setting, off by default): the panel, the bar above the products and Gridbox's
     * product list rendered again for the matching products. Runs at the start of Gridbox's page
     * processing, so Gridbox still adds lazy loading and adaptive images to the new list.
     */
    public function onBeforeRenderGridbox(): void
    {
        $app = $this->getApplication();
        if (!$app->isClient('site') || $app->getDocument()->getType() !== 'html') {
            return;
        }
        $input = $app->getInput();
        if ($input->getCmd('option') !== 'com_gridbox' || $input->getCmd('view') !== 'blog' || $input->getCmd('tmpl') === 'component') {
            return;
        }
        $params = $this->savedParams() ?? $this->params;
        if (!$params->get('filters_enabled', 0)) {
            return;
        }
        // Gridbox's search, its own "items filter", tag and author listings stay as they are
        foreach (['search', 'query', 'tag', 'author'] as $key) {
            if (trim((string) $input->get($key, '', 'raw')) !== '') {
                return;
            }
        }
        $appId      = $input->getInt('app', 0);
        $categoryId = $input->getInt('id', 0);
        if ($appId <= 0 || !ComponentHelper::isEnabled('com_gridbox')) {
            return;
        }

        $this->loadLanguage();
        $saved        = $this->params;
        $this->params = $params;
        try {
            if (!$this->isEnabledApp($appId) || ($categoryId > 0 && !$this->categoryInApp($categoryId, $appId))) {
                return;
            }
            $categories = $this->loadCategories($appId);
            if ($categoryId > 0 && !isset($categories[$categoryId])) {
                return;
            }
            // products hidden under the subcategories: nothing to filter until a filter is chosen
            $hasChildren = (bool) array_filter($categories, fn ($cat) => $cat->parent === $categoryId);
            $listHidden  = $hasChildren && (bool) $params->get('hide_products', 0)
                && !($params->get('first_page_only', 1) && $input->getInt('page', 1) > 1);

            $body = (new Page($this, $params))->process($app->getBody(), $appId, $categoryId, $categories, $listHidden);
            if ($body !== null) {
                $app->setBody($body);
            }
        } catch (\Throwable $e) {
            $this->logError($e);
        } finally {
            $this->params = $saved;
        }
    }

    /**
     * Cache key of a rendering. Only values with a bounded set of possible values go into it: the
     * currency is the store currency picked (not the raw cookie) and the host is left out (see
     * cached()), so visitors cannot fill the cache with keys of their own.
     */
    private function cacheKey(array $parts): string
    {
        $app = $this->getApplication();

        return md5(implode('|', array_merge([self::VERSION], $parts, [$app->getLanguage()->getTag(),
            implode(',', $this->viewLevels()), Uri::root(true), (string) ($this->storeCurrency()->code ?? '')])));
    }

    /**
     * Rendering from the cache, or rendered and stored. The address of the site (structured data
     * links) is stored as a placeholder and put back on reading: a request with another Host
     * header neither gets its own copy nor plants its host in the copy other visitors get.
     *
     * @return array{0: string, 1: string} html, cache state
     */
    private function cached(string $key, int $minutes, callable $render): array
    {
        $cache = Factory::getContainer()->get(CacheControllerFactoryInterface::class)
            ->createCacheController('output', ['defaultgroup' => self::CACHE_GROUP, 'lifetime' => $minutes, 'caching' => true]);
        $host  = Uri::getInstance()->toString(['scheme', 'host', 'port']);
        $html  = $cache->get($key);
        if (is_string($html)) {
            return [$html === self::CACHE_EMPTY ? '' : str_replace(self::CACHE_HOST, $host, $html), 'hit'];
        }

        $html = (string) $render();
        if ($this->incomplete) {
            // some thumbnails are still to be made: the next visit renders (and caches) again
            return [$html, 'miss, thumbnails pending'];
        }
        $cache->store($html === '' ? self::CACHE_EMPTY : str_replace($host, self::CACHE_HOST, $html), $key);

        return [$html, 'miss'];
    }

    /** Joomla never removes expired cache files on the site by itself: at most once an hour, after the response. */
    public function onAfterRespond(): void
    {
        $app = $this->getApplication();
        if (!$app->isClient('site')) {
            return;
        }
        $stamp = JPATH_CACHE . '/' . self::CACHE_GROUP . '.gc';
        $mtime = @filemtime($stamp);
        if ($mtime && time() - $mtime < 3600) {
            return;
        }
        @touch($stamp);
        try {
            Factory::getContainer()->get(CacheControllerFactoryInterface::class)
                ->createCacheController('output', ['defaultgroup' => self::CACHE_GROUP, 'caching' => true])
                ->cache->gc();
        } catch (\Throwable $e) {
            $this->logError($e);
        }
    }

    /** Errors go to the plugin's own log file (logs/plg_system_bettercategories.php), never to visitors. */
    public function logError(\Throwable $e): void
    {
        $this->log(get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), Log::ERROR);
    }

    /** A line in the plugin's log file; the Filters tab shows the latest ones. */
    public function log(string $message, int $priority = Log::WARNING): void
    {
        static $ready = false;
        try {
            if (!$ready) {
                Log::addLogger(['text_file' => self::LOG_FILE], Log::ALL & ~Log::DEBUG, [self::CACHE_GROUP]);
                $ready = true;
            }
            Log::add($message, $priority, self::CACHE_GROUP);
        } catch (\Throwable $ignored) {
        }
    }

    /**
     * After the plugin settings are saved: clear this plugin's cache and the page caches that may
     * still hold pages (and plugin settings) from before the change, on the site and administrator.
     */
    public function onExtensionAfterSave($event): void
    {
        $args    = method_exists($event, 'getArguments') ? $event->getArguments() : [];
        $context = $args['context'] ?? $args[0] ?? '';
        $table   = $args['subject'] ?? $args['item'] ?? $args[1] ?? null;
        if ($context !== 'com_plugins.plugin' || !is_object($table) || ($table->element ?? '') !== 'bettercategories') {
            return;
        }

        $this->cleanCaches();
    }

    // ---------------------------------------------------------------- warm-up (1.10.0)

    /**
     * What the first visitors waited for, made ahead: the lighter copies of the tile images and the index of the
     * technical parameters and features the filters read from the product descriptions (after a save of the
     * settings, which empties it, the first filtered page read every description of the store). Within the
     * time given; what is left is done by the next run (or by the visits, as before).
     *
     * @param callable|null $say a line of progress (the console)
     *
     * @return array{done: bool, thumbs: array, index: array<int, int>}
     */
    public function warmUp(float $seconds = 50.0, ?callable $say = null): array
    {
        $say   = $say ?? static function (string $line): void {
        };
        // within the time limit of PHP (the Scheduler may run in a web request): longer when PHP allows it, else shorter
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && $limit < $seconds + 10 && !(function_exists('set_time_limit') && @set_time_limit((int) ceil($seconds) + 10))) {
            $seconds = max(5.0, $limit - 8.0);
        }
        $until = microtime(true) + max(5.0, $seconds);
        $this->loadLanguage();
        $this->params       = $this->savedParams() ?? $this->params;
        $this->warmLanguage = (string) ComponentHelper::getParams('com_languages')->get('site', 'en-GB');
        $done               = true;

        // the lighter copies of the images
        $thumbs = ['off' => true];
        $p      = $this->settings();
        if ($p['thumbs'] && function_exists('imagewebp')) {
            $this->thumbsMade = 0;
            do {
                $thumbs = $this->generateThumbnails(min(8.0, max(0.5, $until - microtime(true) - 2)), false);
                if (isset($thumbs['error'])) {
                    break;
                }
                $say(sprintf('thumbnails: %d of %d ready', $thumbs['ready'], $thumbs['total']));
            } while (empty($thumbs['done']) && microtime(true) < $until - 2);
            $thumbs['made'] = $this->thumbsMade;
            $done           = $done && !empty($thumbs['done']);
            if ($this->thumbsMade > 0) {
                // lists kept with the full-size images take the new copies
                $this->cleanPluginCache();
            }
        }

        // the index of the filters, store by store, within the time (between chunks of products)
        $index   = [];
        $filtersOn = (bool) $this->params->get('filters_enabled', 0);
        if ($filtersOn) {
            foreach ($this->storeIds() as $appId) {
                if (microtime(true) >= $until - 2) {
                    $done = false;
                    break;
                }
                $filters           = new \Merserwis\Plugin\System\BetterCategories\Filter\Filters($this, $this->params);
                $filters->warming  = true;
                $filters->deadline = $until - 2;
                $defs              = $filters->definitions($appId);
                $index[$appId]     = \count($defs ? $filters->products($appId, 0, $this->loadCategories($appId), $defs) : []);
                $say(sprintf('filters: store %d, %d products%s', $appId, $index[$appId], $filters->indexIncomplete ? ' (index not finished: time)' : ''));
                if ($filters->indexIncomplete) {
                    $done = false;
                    break;
                }
            }
        }
        $this->warmLanguage = null;

        return ['done' => $done, 'thumbs' => $thumbs, 'index' => $index, 'filters' => $filtersOn];
    }

    /**
     * The Filter Statistics page (1.11.1): for a value of a filter that found nothing, the products of the categories where
     * that happened which hold no value of the filter at all — a parameter missing from the description, a field left
     * empty: the ones to complete. Read as the site reads them (its default language). null for a filter every product
     * has (price, sale, stock) or one no longer set.
     *
     * @param  array<int, int[]>  $where  store id => category ids (0: the home page of the store)
     *
     * @return array{ids: int[], incomplete: bool}|null  incomplete: the index of the descriptions was not finished in time
     */
    public function productsWithoutValue(string $key, array $where, float $until): ?array
    {
        $this->warmLanguage = (string) ComponentHelper::getParams('com_languages')->get('site', 'en-GB');
        $ids   = [];
        $known = $incomplete = false;
        try {
            foreach ($where as $appId => $cats) {
                // one object a store: its definitions are kept in it
                $filters           = new \Merserwis\Plugin\System\BetterCategories\Filter\Filters($this, $this->params);
                $filters->deadline = $until;
                $defs              = $filters->definitions((int) $appId);
                $def               = array_values(array_filter($defs, fn (array $d): bool => $d['key'] === $key))[0] ?? null;
                if (!$def || !\in_array($def['type'], ['field', 'param', 'feature'], true)) {
                    continue;
                }
                $known      = true;
                $categories = $this->loadCategories((int) $appId);
                foreach ($cats as $categoryId) {
                    if ($categoryId > 0 && !isset($categories[$categoryId])) {
                        continue;
                    }
                    foreach ($filters->products((int) $appId, (int) $categoryId, $categories, $defs) as $id => $product) {
                        if (!$filters->hasValues($def, $product)) {
                            $ids[$id] = true;
                        }
                    }
                    if ($filters->indexIncomplete || microtime(true) >= $until) {
                        $incomplete = true;
                        break 2;
                    }
                }
            }
        } finally {
            $this->warmLanguage = null;
        }

        // an unfinished index leaves products without the values not read yet: no list rather than a wrong one
        return $known ? ['ids' => $incomplete ? [] : array_keys($ids), 'incomplete' => $incomplete] : null;
    }

    /** The stores the plugin works on: those chosen, else every store of Gridbox. */
    private function storeIds(): array
    {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $this->params->get('app_ids', '')))));
        if ($ids) {
            return $ids;
        }
        $db = $this->db();

        return array_map('intval', $db->setQuery($db->createQuery()->select($db->quoteName('id'))->from($db->quoteName('#__gridbox_app'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('products')))->loadColumn() ?: []);
    }

    /** The language of the content shown: the page's, or in the warm-up the site's default. */
    public function contentLanguage(): string
    {
        return $this->warmLanguage ?? $this->getApplication()->getLanguage()->getTag();
    }

    /**
     * Options of a cache of the plugin read by the site: from the console or the administrator (the warm-up) the
     * site's language, as the name of a cache file holds it (the folder is the same for every application:
     * JPATH_CACHE is administrator/cache in Joomla 6, or the folder of the configuration).
     */
    public function siteCache(array $options): array
    {
        if (!$this->getApplication()->isClient('site')) {
            $options['language'] = $this->contentLanguage();
        }

        return $options;
    }

    /** Only this plugin's cache (the lists), in every cache folder. */
    private function cleanPluginCache(): void
    {
        $factory = Factory::getContainer()->get(CacheControllerFactoryInterface::class);
        foreach (array_unique(array_filter([JPATH_SITE . '/cache', JPATH_ADMINISTRATOR . '/cache', JPATH_CACHE, (string) $this->getApplication()->get('cache_path', '')])) as $base) {
            try {
                $factory->createCacheController('callback', ['defaultgroup' => self::CACHE_GROUP, 'cachebase' => $base])->clean(self::CACHE_GROUP);
            } catch (\Throwable $e) {
            }
        }
    }

    /** Joomla's Scheduler: the routine in the list of task types. */
    public function onTaskOptionsList($event): void
    {
        $this->loadLanguage();
        $subject = $event->getArgument('subject');
        if (\is_object($subject) && method_exists($subject, 'addOptions')) {
            $subject->addOptions([self::TASK_WARMUP => 'PLG_SYSTEM_BETTERCATEGORIES_TASK_WARMUP']);
        }
    }

    /** Joomla's Scheduler: runs the warm-up (within 50 seconds; the rest on the next run). */
    public function onExecuteTask($event): void
    {
        if (!method_exists($event, 'getRoutineId') || $event->getRoutineId() !== self::TASK_WARMUP) {
            return;
        }
        $start  = microtime(true);
        $status = 0;
        try {
            // the Scheduler keeps the run (time, exit code); the plugin's log only errors (the Filters tab shows its lines as problems)
            $this->warmUp(50.0);
        } catch (\Throwable $e) {
            $this->logError($e);
            $status = 5;
        }
        $subject = $event->getArgument('subject');
        $end     = microtime(true);
        $event->setResult(['logCategory' => \is_object($subject) ? ($subject->logCategory ?? 'scheduler') : 'scheduler', 'plugin' => $this->_name,
            'startTime' => $start, 'endTime' => $end, 'duration' => $end - $start, 'status' => $status]);
    }

    /** The console (cli/joomla.php): the command bettercategories:warmup. */
    public function onBeforeExecute($event): void
    {
        $app = method_exists($event, 'getApplication') ? $event->getApplication() : null;
        if ($app instanceof \Joomla\CMS\Application\ConsoleApplication) {
            $app->addCommand(new \Merserwis\Plugin\System\BetterCategories\Console\WarmupCommand($this));
        }
    }

    /** Clears this plugin's cache and the page caches that may hold pages rendered with old settings. */
    /**
     * Gridbox's joined style sheets (templates/gridbox/css/min/<md5 of the file names>.min.css) are named
     * by the list of files, not by their content: after an update of this plugin Gridbox kept serving
     * the old filters.css inside them. They are removed — as Gridbox does when its cache is cleared —
     * and made again with the current files on the next page view. The pages kept by MerTools are
     * marked as stale too (Joomla's page cache is emptied by cleanCaches), so no kept page asks for a
     * joined file that is being made again.
     */
    public static function refreshGridboxStyles(): void
    {
        foreach (glob(JPATH_ROOT . '/templates/gridbox/css/min/*.min.css') ?: [] as $file) {
            if (strpos(basename($file), 'index.') !== 0) {
                @unlink($file);
            }
        }
        $bases = [JPATH_SITE . '/cache', JPATH_ADMINISTRATOR . '/cache'];
        try {
            $path = (string) Factory::getApplication()->get('cache_path', '');
            if ($path !== '') {
                $bases[] = $path;
            }
        } catch (\Throwable $e) {
        }
        foreach (array_unique($bases) as $base) {
            if (is_dir($base . '/mertools_page')) {
                @file_put_contents($base . '/mertools_page/purged', sprintf('%.6F', microtime(true)), LOCK_EX);
            }
        }
    }

    private function cleanCaches(): void
    {
        self::refreshGridboxStyles();
        $factory = Factory::getContainer()->get(CacheControllerFactoryInterface::class);
        $bases = [JPATH_SITE . '/cache', JPATH_ADMINISTRATOR . '/cache', JPATH_CACHE];
        try {
            // a cache folder set in Joomla's configuration (the pages of the site are kept there)
            $path = (string) Factory::getApplication()->get('cache_path', '');
            if ($path !== '') {
                $bases[] = $path;
            }
        } catch (\Throwable $e) {
        }
        foreach (array_unique($bases) as $base) {
            foreach ([self::CACHE_GROUP, \Merserwis\Plugin\System\BetterCategories\Filter\Filters::CACHE_GROUP, 'com_plugins', 'page', 'gridbox'] as $group) {
                try {
                    $factory->createCacheController('callback', ['defaultgroup' => $group, 'cachebase' => $base])->clean($group);
                } catch (\Throwable $e) {
                }
            }
        }
    }

    /** The plugin settings as saved in #__extensions (null when they cannot be read). */
    private function savedParams(): ?Registry
    {
        if ($this->saved !== false) {
            return $this->saved;
        }

        return $this->saved = $this->readSavedParams();
    }

    private function readSavedParams(): ?Registry
    {
        try {
            $db    = $this->db();
            $query = $db->createQuery()
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('bettercategories'));
            $json = $db->setQuery($query)->loadResult();

            return is_string($json) && $json !== '' ? new Registry($json) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function isEnabledApp(int $appId): bool
    {
        $ids = array_filter(array_map('intval', explode(',', (string) $this->params->get('app_ids', ''))));
        if ($ids) {
            return in_array($appId, $ids, true);
        }

        $db    = $this->db();
        $query = $db->createQuery()
            ->select($db->quoteName('type'))
            ->from($db->quoteName('#__gridbox_app'))
            ->where($db->quoteName('id') . ' = ' . $appId);

        return $db->setQuery($query)->loadResult() === 'products';
    }

    /** The store app is shown to this visitor by Gridbox: published, of the page's language or all, an access level of the visitor. */
    public function appVisible(int $appId): bool
    {
        $db    = $this->db();
        $query = $db->createQuery()
            ->select('1')
            ->from($db->quoteName('#__gridbox_app'))
            ->where($db->quoteName('id') . ' = ' . $appId)
            ->where($db->quoteName('published') . ' = 1')
            ->whereIn($db->quoteName('access'), $this->viewLevels())
            ->whereIn($db->quoteName('language'), [$this->getApplication()->getLanguage()->getTag(), '*'], \Joomla\Database\ParameterType::STRING);

        return (bool) $db->setQuery($query, 0, 1)->loadResult();
    }

    // ---------------------------------------------------------------- position in the page

    /**
     * Offset in the page where the block goes, or null when the anchor element is missing.
     * Anchors are Gridbox elements: the product list (.ba-item-blog-posts, Gridbox 3 .ba-item-category-list), the category header
     * (.ba-item-category-intro), the page content wrapper, or any element by its id (item-…).
     */
    private function findInsertPosition(string $body, string $position, string $itemId): ?int
    {
        $bodyStart = stripos($body, '<body');
        if ($bodyStart === false) {
            return null;
        }

        $position = in_array($position, self::POSITIONS, true) ? $position : 'before_products';

        switch ($position) {
            case 'page_top':
                if (preg_match('#<div\b[^>]*\sclass="(?:[^"]*\s)?ba-gridbox-page(?:\s[^"]*)?"[^>]*>#i', $body, $m, PREG_OFFSET_CAPTURE, $bodyStart)) {
                    return $m[0][1] + strlen($m[0][0]);
                }
                break;

            case 'after_intro':
                $start = $this->findElementStart($body, '#<div\b[^>]*\sclass="(?:[^"]*\s)?ba-item-category-intro[\s"]#i', $bodyStart);
                $end   = $start === null ? null : $this->findElementEnd($body, $start);
                if ($end !== null) {
                    return $end;
                }
                break;

            case 'before_item':
            case 'after_item':
                $itemId = preg_replace('/[^A-Za-z0-9_-]/', '', $itemId);
                if ($itemId !== '') {
                    $start = $this->findElementStart($body, '#<div\b[^>]*\sid="' . preg_quote($itemId, '#') . '"#i', $bodyStart);
                    $end   = $start === null ? null : ($position === 'before_item' ? $start : $this->findElementEnd($body, $start));
                    if ($end !== null) {
                        return $end;
                    }
                }
                break;

            case 'after_products':
                $start = $this->findElementStart($body, GridboxList::LIST_TAG, $bodyStart);
                $end   = $start === null ? null : $this->findElementEnd($body, $start);
                if ($end !== null) {
                    return $end;
                }
                break;
        }

        // before_products, and the fallback when the chosen anchor is not on the page; with product filters
        // above their bar (number of products, chosen filters)
        $mark = strpos($body, Page::MARK_START, $bodyStart);
        if ($mark !== false) {
            return $mark;
        }

        return $this->findElementStart($body, GridboxList::LIST_TAG, $bodyStart);
    }

    private function findElementStart(string $body, string $pattern, int $offset): ?int
    {
        return preg_match($pattern, $body, $m, PREG_OFFSET_CAPTURE, $offset) ? $m[0][1] : null;
    }

    /**
     * Offset right after the </div> closing the <div> that starts at $start (div nesting counted).
     */
    private function findElementEnd(string $body, int $start): ?int
    {
        $depth  = 0;
        $offset = $start;
        while (preg_match('#<(/?)div\b[^>]*>#i', $body, $tag, PREG_OFFSET_CAPTURE, $offset)) {
            $depth += $tag[1][0] === '/' ? -1 : 1;
            $offset = $tag[0][1] + strlen($tag[0][0]);
            if ($depth === 0) {
                return $offset;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------- data

    public function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    /** @return int[] */
    public function viewLevels(): array
    {
        if ($this->levels === null) {
            $user         = $this->getApplication()->getIdentity();
            $this->levels = array_map('intval', $user ? $user->getAuthorisedViewLevels() : [1]) ?: [1];
        }

        return $this->levels;
    }

    /**
     * Published categories of the app the visitor may see (same rules as Gridbox's categories element).
     *
     * @return array<int, object>
     */
    public function loadCategories(int $appId): array
    {
        $db    = $this->db();
        $lang  = $this->getApplication()->getLanguage()->getTag();
        $query = $db->createQuery()
            ->select($db->quoteName(['id', 'title', 'parent', 'image']))
            ->from($db->quoteName('#__gridbox_categories'))
            ->where($db->quoteName('app_id') . ' = ' . $appId)
            ->where($db->quoteName('published') . ' = 1')
            ->where($db->quoteName('access') . ' IN (' . implode(',', $this->viewLevels()) . ')')
            ->order($db->quoteName('order_list') . ' ASC, ' . $db->quoteName('id') . ' ASC');
        // on the site the categories of the page's language; in the administrator (preview, thumbnails) those of every language,
        // not only of the administrator's own
        if ($this->getApplication()->isClient('site')) {
            $query->where($db->quoteName('language') . ' IN (' . $db->quote($lang) . ', ' . $db->quote('*') . ')');
        }

        $categories = [];
        foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row) {
            $row->id     = (int) $row->id;
            $row->parent = (int) $row->parent;
            $row->count  = 0;
            $row->topHits  = -1;
            $row->topImage = '';
            $row->priceFrom = null;
            $categories[$row->id] = $row;
        }

        // A category under an unpublished or hidden parent is not reachable: drop the whole branch.
        foreach ($categories as $id => $cat) {
            $parent = $cat->parent;
            $guard  = 0;
            while ($parent !== 0 && isset($categories[$parent]) && $guard++ < 50) {
                $parent = $categories[$parent]->parent;
            }
            if ($parent !== 0) {
                unset($categories[$id]);
            }
        }

        return $categories;
    }

    /**
     * Product count of every category including its subcategories: the visible products by primary
     * category plus the additional category map, without the subscription add-ons Gridbox hides from
     * listings — each product once, as the product list of the category page shows it. (Gridbox's
     * own Categories element adds the two up, so a product in two subcategories of one parent, or
     * mapped to a category under its own, counts twice there; 1.9.1.)
     *
     * The primary categories are counted by the database, as before; only the products with additional
     * categories (few) are read one by one, and each adds 1 to the categories its additional ones reach
     * and its primary one does not.
     */
    private function addCounts(array $categories): void
    {
        if (!$categories) {
            return;
        }

        $db  = $this->db();
        $ids = implode(',', array_map('intval', array_keys($categories)));

        $primary = $this->visibleProductsQuery()
            ->select(['p.page_category AS category_id', 'COUNT(p.id) AS total'])
            ->where('p.page_category IN (' . $ids . ')')
            ->group('p.page_category');
        try {
            foreach ($db->setQuery($primary)->loadObjectList() ?: [] as $row) {
                $total = (int) $row->total;
                $this->walkUp($categories, (int) $row->category_id, function ($cat) use ($total) {
                    $cat->count += $total;
                });
            }
        } catch (\Throwable $e) {
            $this->logError($e);
        }

        $mapped = $this->visibleProductsQuery()
            ->select(['p.id', 'p.page_category', 'pm.category_id'])
            ->innerJoin($db->quoteName('#__gridbox_category_page_map', 'pm') . ' ON pm.page_id = p.id')
            ->where('pm.category_id IN (' . $ids . ')');
        $products = [];
        try {
            foreach ($db->setQuery($mapped)->loadRowList() ?: [] as [$id, $primaryId, $categoryId]) {
                $products[(int) $id]['primary'] = (int) $primaryId;
                $products[(int) $id]['mapped'][] = (int) $categoryId;
            }
        } catch (\Throwable $e) {
            $this->logError($e);
        }
        foreach ($products as $product) {
            $counted = [];
            $this->walkUp($categories, $product['primary'], function ($cat) use (&$counted) {
                $counted[$cat->id] = true;
            });
            foreach ($product['mapped'] as $categoryId) {
                $this->walkUp($categories, $categoryId, function ($cat) use (&$counted) {
                    if (!isset($counted[$cat->id])) {
                        $counted[$cat->id] = true;
                        $cat->count++;
                    }
                });
            }
        }
    }

    /**
     * Published, currently live, visible products of the store (#__gridbox_pages AS p), without
     * the subscription add-ons Gridbox hides from listings. Selects nothing yet.
     */
    public function visibleProductsQuery(): \Joomla\Database\QueryInterface
    {
        $db     = $this->db();
        $now    = $db->quote($this->siteNow());
        $null   = $db->quote($db->getNullDate());
        $lang   = $this->contentLanguage();
        $hidden = $this->hiddenProducts();

        $query = $db->createQuery()
            ->from($db->quoteName('#__gridbox_pages', 'p'))
            ->where('p.published = 1')
            ->where('p.created <= ' . $now)
            ->where('(p.end_publishing = ' . $null . ' OR p.end_publishing >= ' . $now . ')')
            ->where('p.language IN (' . $db->quote($lang) . ', ' . $db->quote('*') . ')')
            ->where('p.page_access IN (' . implode(',', $this->viewLevels()) . ')')
            ->where($db->quoteName('p.page_category') . ' <> ' . $db->quote('trashed'));

        if ($hidden) {
            $query->where('p.id NOT IN (' . implode(',', $hidden) . ')');
        }

        return $query;
    }

    /**
     * Image of the most viewed visible product in each category subtree (primary category and the
     * additional category map), used for tiles without an own image. A product without an intro
     * image gives the first image of its gallery, as Gridbox shows it (1.9.1).
     */
    private function addTopProductImages(int $appId, array $categories): void
    {
        $db    = $this->db();
        $empty = '(' . $db->quoteName('p.intro_image') . ' = ' . $db->quote('') . ' OR ' . $db->quoteName('p.intro_image') . ' IS NULL)';

        // with an intro image, then (read apart, few) without one
        foreach ([false, true] as $withoutImage) {
            $sets = [];
            foreach (['primary', 'mapped'] as $kind) {
                $query = $this->visibleProductsQuery()
                    ->select(['p.id', $kind === 'primary' ? 'p.page_category AS category_id' : 'pm.category_id', 'p.hits', 'p.intro_image'])
                    ->where('p.app_id = ' . $appId)
                    ->where($withoutImage ? $empty : $db->quoteName('p.intro_image') . ' <> ' . $db->quote(''));
                if ($kind === 'mapped') {
                    $query->innerJoin($db->quoteName('#__gridbox_category_page_map', 'pm') . ' ON pm.page_id = p.id');
                }
                try {
                    $sets[] = $db->setQuery($query)->loadObjectList() ?: [];
                } catch (\Throwable $e) {
                    $this->logError($e);
                }
            }
            $gallery = [];
            if ($withoutImage) {
                $missing = [];
                foreach ($sets as $rows) {
                    foreach ($rows as $row) {
                        $missing[(int) $row->id] = true;
                    }
                }
                $gallery = $missing ? $this->galleryImages($appId, array_keys($missing)) : [];
            }

            foreach ($sets as $rows) {
                foreach ($rows as $row) {
                    $hits  = (int) $row->hits;
                    $image = $withoutImage ? ($gallery[(int) $row->id] ?? '') : trim((string) $row->intro_image);
                    if ($image === '') {
                        continue;
                    }
                    $this->walkUp($categories, (int) $row->category_id, function ($cat) use ($hits, $image) {
                        if ($hits > $cat->topHits) {
                            $cat->topHits  = $hits;
                            $cat->topImage = $image;
                        }
                    });
                }
            }
        }
    }

    /**
     * The images Gridbox shows for a product without an intro image (GridboxHelper::getProductImages): the
     * first Product slideshow or Product gallery field of the app (in the order of the app's fields) that
     * has a published image, its first one — a path, or the id of a file uploaded to the product
     * (components/com_gridbox/assets/uploads/app-<app>/<file>). Rows of fields no longer in the app are
     * left out, as Gridbox leaves them.
     *
     * @param int[] $ids
     *
     * @return array<int, string> product id => image
     */
    private function galleryImages(int $appId, array $ids): array
    {
        $db     = $this->db();
        $images = [];
        $files  = [];
        try {
            foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
                $query = $db->createQuery()
                    ->select(['pf.page_id', 'pf.value'])
                    ->from($db->quoteName('#__gridbox_page_fields', 'pf'))
                    ->innerJoin($db->quoteName('#__gridbox_fields', 'f') . ' ON pf.field_id = f.id')
                    ->where('pf.page_id IN (' . implode(',', $chunk) . ')')
                    ->where('pf.field_type IN (' . $db->quote('product-slideshow') . ', ' . $db->quote('product-gallery') . ')')
                    ->where('f.app_id = ' . $appId)
                    ->order('pf.page_id ASC, f.id ASC');
                foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row) {
                    $id = (int) $row->page_id;
                    if (isset($images[$id])) {
                        continue;
                    }
                    foreach ((array) json_decode((string) $row->value) as $item) {
                        $img = \is_object($item) ? trim((string) ($item->img ?? '')) : '';
                        if ($img === '' || !empty($item->unpublish)) {
                            continue;
                        }
                        $images[$id] = $img;
                        if (ctype_digit($img)) {
                            $files[(int) $img] = $id;
                        }
                        break;
                    }
                }
            }
            if ($files) {
                // a file of the product itself, as Gridbox reads them (GridboxHelper::getDesktopFieldFiles)
                $query = $db->createQuery()
                    ->select($db->quoteName(['id', 'page_id', 'app_id', 'filename']))
                    ->from($db->quoteName('#__gridbox_fields_desktop_files'))
                    ->where($db->quoteName('id') . ' IN (' . implode(',', array_keys($files)) . ')');
                $paths = [];
                foreach ($db->setQuery($query)->loadObjectList() ?: [] as $file) {
                    if ((int) $file->page_id === ($files[(int) $file->id] ?? 0)) {
                        $paths[(string) (int) $file->id] = 'components/com_gridbox/assets/uploads/app-' . (int) $file->app_id . '/' . $file->filename;
                    }
                }
                foreach ($images as $id => $img) {
                    if (ctype_digit($img)) {
                        $images[$id] = $paths[$img] ?? '';
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logError($e);
        }

        return array_filter($images, fn ($img) => $img !== '' && !ctype_digit($img));
    }

    /**
     * Internal link of a Gridbox category with the Itemid Gridbox itself would pick
     * (GridboxHelper::getGridboxCategoryLinks): the menu item of the category, else of the nearest
     * parent category, else of the whole app, else the home item when it is a Gridbox page.
     */
    private function categoryLink(int $appId, int $categoryId, array $categories): string
    {
        $link  = 'index.php?option=com_gridbox&view=blog&app=' . $appId . '&id=' . $categoryId;
        $items = $this->gridboxMenuItems();

        $find = function (int $id) use ($items, $appId): int {
            foreach ($items as $item) {
                $q = $item->query ?? [];
                if (($q['view'] ?? '') === 'blog' && (int) ($q['app'] ?? 0) === $appId && isset($q['id']) && (int) $q['id'] === $id) {
                    return (int) $item->id;
                }
            }

            return 0;
        };

        $itemId = $find($categoryId);
        $parent = $categories[$categoryId]->parent ?? 0;
        $guard  = 0;
        while ($itemId === 0 && $parent > 0 && $guard++ < 50) {
            $itemId = $find($parent);
            $parent = $categories[$parent]->parent ?? 0;
        }
        if ($itemId === 0) {
            $itemId = $find(0);
        }
        if ($itemId === 0) {
            $home   = $this->getApplication()->getMenu('site')->getDefault($this->getApplication()->getLanguage()->getTag());
            $itemId = $home && $home->component === 'com_gridbox' ? (int) $home->id : 0;
        }

        return $link . '&Itemid=' . $itemId;
    }

    /** @return object[] */
    private function gridboxMenuItems(): array
    {
        if ($this->gridboxMenu === null) {
            // AbstractMenu::getItems() reads a deprecated user getter in Joomla 6: filter the items here.
            $componentId       = (int) ComponentHelper::getComponent('com_gridbox')->id;
            $levels            = $this->viewLevels();
            $tag               = $this->getApplication()->getLanguage()->getTag();
            // the items of the page's language and of all languages, those of the page's language first (a multilingual
            // site keeps its links in the visitor's language)
            $this->gridboxMenu = array_values(array_filter(
                $this->getApplication()->getMenu('site')->getMenu(),
                fn ($item) => (int) $item->component_id === $componentId && in_array((int) $item->access, $levels, true)
                    && in_array((string) ($item->language ?? '*'), [$tag, '*', ''], true)
            ));
            usort($this->gridboxMenu, fn ($a, $b) => ((string) ($b->language ?? '') === $tag) <=> ((string) ($a->language ?? '') === $tag));
        }

        return $this->gridboxMenu;
    }

    /**
     * Administrator live preview (com_ajax): renders the list from the unsaved form values.
     * POST jform[params][...], category (0 = store home), token. Returns html + categories with children.
     */
    public function onAjax($event): void
    {
        $app = $this->getApplication();
        // 1.11.0: a filtered page seen by a visitor (filters.js), for the statistics of the filters: no token (a page
        // from a page cache has none), the page's own signature instead
        if ($app->isClient('site') && $app->getInput()->getMethod() === 'POST' && $app->getInput()->post->getCmd('bc_action', '') === 'stat') {
            $counted = false;
            try {
                $this->params = $this->savedParams() ?? $this->params;
                if ($this->params->get('filters_enabled', 0) && $this->params->get('filter_stats', 1)) {
                    $counted = Stats::receive($this->db(), $app->getInput()->post->getString('stat', ''), $app->getInput()->post->getAlnum('sig', ''),
                        (string) $app->getInput()->server->getString('HTTP_USER_AGENT', ''), $this->siteDay(),
                        // the visitor's address as Joomla sees it (behind a proxy with "Behind Load Balancer" on), with the browser:
                        // visitors behind one proxy are not one visitor
                        \Joomla\Utilities\IpHelper::getIp() . '|' . $app->getInput()->server->getString('HTTP_USER_AGENT', ''));
                }
            } catch (\Throwable $e) {
                $this->logError($e);
            }
            $this->ajaxResult($event, ['counted' => $counted]);

            return;
        }
        $this->loadLanguage();
        if (!$app->isClient('administrator') || !Session::checkToken() || !$app->getIdentity()?->authorise('core.manage', 'com_plugins')) {
            $app->setHeader('status', '403', true);
            $this->ajaxResult($event, ['error' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_NOT_ALLOWED')]);

            return;
        }

        $action = $app->getInput()->post->getCmd('bc_action', 'preview');
        // actions that write files or settings need the right to edit plugins, not only to see them
        if (in_array($action, ['import', 'reset', 'thumbs', 'thumbs_clear', 'clearcache'], true) && !$app->getIdentity()->authorise('core.edit', 'com_plugins')) {
            $app->setHeader('status', '403', true);
            $this->ajaxResult($event, ['error' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_NOT_ALLOWED_EDIT')]);

            return;
        }
        if ($action === 'import') {
            $this->ajaxResult($event, $this->importSettings());

            return;
        }
        if ($action === 'thumbs_clear') {
            $this->ajaxResult($event, $this->clearThumbnails());

            return;
        }
        if ($action === 'reset') {
            $this->ajaxResult($event, $this->resetSettings($app->getInput()->post->getInt('keep_site', 1) === 1));

            return;
        }
        if ($action === 'clearcache') {
            // the control panel's button: as after a save of the settings
            $this->cleanCaches();
            $this->ajaxResult($event, ['cleared' => true]);

            return;
        }

        $form   = (array) $app->getInput()->post->get('jform', [], 'array');
        $posted = \is_array($form['params'] ?? null) ? $form['params'] : [];
        // a page of the administrator (com_bettercategories) sends the settings of that page only: the others are the saved ones.
        // The page names its settings (bc_fields): one of them not sent (a list of rows emptied) is empty, not the saved one
        if ($app->getInput()->post->getInt('bc_partial', 0) === 1) {
            // the defaults first: a setting never saved is in an exported file with its value, as the plugin's full form gave it
            $others = array_replace($this->defaultParams(), $this->savedParams()?->toArray() ?? []);
            foreach (explode(',', (string) $app->getInput()->post->getString('bc_fields', '')) as $name) {
                unset($others[trim($name)]);
            }
            $posted = array_replace($others, $posted);
        }
        $saved  = $this->params;
        $this->params  = new Registry($posted);
        $this->preview = true;

        try {
            if ($action === 'export') {
                $this->ajaxResult($event, $this->exportSettings($app->getInput()->post->getCmd('scope', 'all')));

                return;
            }
            if ($action === 'thumbs') {
                $this->ajaxResult($event, $this->generateThumbnails());

                return;
            }

            $appId = $this->previewApp();
            if ($appId === 0) {
                $this->ajaxResult($event, ['error' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_NO_STORE')]);

                return;
            }

            $categories = $this->loadCategories($appId);
            // every category as an indented tree (last-level pages show the sibling bar)
            $tree     = [['id' => 0, 'title' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_PREVIEW_STORE_HOME')]];
            $children = [];
            foreach ($categories as $cat) {
                $children[$cat->parent][] = $cat;
            }
            $walk = function (int $parent, int $depth) use (&$walk, &$tree, $children): void {
                foreach ($depth < 50 ? ($children[$parent] ?? []) : [] as $cat) {
                    $tree[] = ['id' => $cat->id, 'title' => str_repeat('— ', $depth) . $cat->title];
                    $walk($cat->id, $depth + 1);
                }
            };
            $walk(0, 1);

            $categoryId = $app->getInput()->post->getInt('category', 0);
            if (!isset($categories[$categoryId])) {
                $categoryId = 0;
            }
            $hasChildren = (bool) array_filter($categories, fn ($cat) => $cat->parent === $categoryId);

            $this->ajaxResult($event, [
                'html'         => $this->render($appId, $categoryId),
                'categories'   => $tree,
                'category'     => $categoryId,
                'hideProducts' => $hasChildren && (bool) $this->params->get('hide_products', 0),
            ]);
        } catch (\Throwable $e) {
            // details in the Joomla log; the message only with debugging on (it may name tables and paths)
            $this->logError($e);
            $this->ajaxResult($event, ['error' => defined('JDEBUG') && JDEBUG ? $e->getMessage() : Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_GENERIC')]);
        } finally {
            $this->params  = $saved;
            $this->preview = false;
        }
    }

    private function ajaxResult($event, array $data): void
    {
        if (method_exists($event, 'addResult')) {
            // Joomla 5/6 AjaxEvent (ResultAwareInterface)
            $event->addResult($data);
        } else {
            $result   = $event->getArgument('result') ?? [];
            $result[] = $data;
            $event->setArgument('result', $result);
        }
    }

    /** First store app handled by the plugin (the "Gridbox app IDs" setting, or any Products app). */
    private function previewApp(): int
    {
        $ids = array_filter(array_map('intval', explode(',', (string) $this->params->get('app_ids', ''))));
        if ($ids) {
            return (int) reset($ids);
        }

        $db    = $this->db();
        $query = $db->createQuery()
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__gridbox_app'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('products'))
            ->order($db->quoteName('id') . ' ASC');

        return (int) $db->setQuery($query, 0, 1)->loadResult();
    }

    private function walkUp(array $categories, int $id, callable $fn): void
    {
        $guard = 0;
        while (isset($categories[$id]) && $guard++ < 50) {
            $fn($categories[$id]);
            $id = $categories[$id]->parent;
        }
    }

    /**
     * Products Gridbox hides from listings: those a subscription product removes after purchase
     * (store product data: product_type "subscription", action "products"/"full", remove = true).
     *
     * @return int[]
     */
    private function hiddenProducts(): array
    {
        if ($this->hidden !== null) {
            return $this->hidden;
        }

        $this->hidden = [];
        try {
            $db    = $this->db();
            $query = $db->createQuery()
                ->select($db->quoteName('subscription'))
                ->from($db->quoteName('#__gridbox_store_product_data'))
                ->where($db->quoteName('product_type') . ' = ' . $db->quote('subscription'));

            foreach ($db->setQuery($query)->loadColumn() ?: [] as $json) {
                $sub = json_decode((string) $json);
                if (is_object($sub) && in_array($sub->action ?? '', ['products', 'full'], true) && !empty($sub->remove)) {
                    foreach ((array) ($sub->products ?? []) as $id) {
                        $this->hidden[] = (int) (is_object($id) ? ($id->id ?? 0) : $id);
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        $this->hidden = array_values(array_filter(array_unique($this->hidden)));

        return $this->hidden;
    }

    /**
     * Icons chosen in the plugin settings (the rows of "own category images"): category id => the
     * icon HTML (a Font Awesome icon inline, a file, or the classes of another icon font).
     *
     * @return array<int, string>
     */
    private function categoryIcons(): array
    {
        $icons = [];
        foreach ((array) $this->params->get('category_images', []) as $row) {
            $row = (array) $row;
            $id  = (int) ($row['category'] ?? 0);
            if ($id > 0) {
                $html = $this->iconHtml((string) ($row['icon'] ?? ''), (string) ($row['icon_file'] ?? ''));
                if ($html !== '') {
                    $icons[$id] = $html;
                }
            }
        }

        return $icons;
    }

    /** The HTML of an icon (see Icon\Icons): a file, a Font Awesome icon as inline SVG, or font classes. */
    public function iconHtml(string $icon, string $file): string
    {
        static $icons = null;
        $icons ??= new Icons(JPATH_ROOT . '/media/plg_system_bettercategories/icons/fa');

        return $icons->html($icon, $file, 'bc-icon', fn (string $f): string => $this->imageUrl($f));
    }

    /** @return array<int, string> category id => image chosen in the plugin settings */
    private function manualImages(): array
    {
        $images = [];
        foreach ((array) $this->params->get('category_images', []) as $row) {
            $row   = (array) $row;
            $id    = (int) ($row['category'] ?? 0);
            $image = trim((string) ($row['image'] ?? ''));
            if ($id > 0 && $image !== '') {
                $images[$id] = $image;
            }
        }

        return $images;
    }

    private function imageUrl(string $image): string
    {
        $image = trim($image);
        if ($image === '') {
            return '';
        }

        $image = HTMLHelper::cleanImageURL($image)->url;
        if (preg_match('#^(https?:)?//#i', $image)) {
            return $image;
        }

        // a site in a subfolder: an address that already starts with the folder (/shop/images/…) gets it once, as in localImage()
        $root = Uri::root(true);
        if ($root !== '' && str_starts_with($image, $root . '/')) {
            $image = substr($image, \strlen($root));
        }
        $path = implode('/', array_map('rawurlencode', array_map('rawurldecode', explode('/', ltrim($image, '/')))));

        return ($this->preview ? rtrim(Uri::root(), '/') : Uri::root(true)) . '/' . $path;
    }

    // ---------------------------------------------------------------- output

    private function render(int $appId, int $categoryId): string
    {
        $categories = $this->loadCategories($appId);
        if ($categoryId > 0 && !isset($categories[$categoryId])) {
            return '';
        }

        // Settings of this level of the category tree (per-level overrides); restored afterwards.
        $saved        = $this->params;
        $this->params = $this->levelParams($categories, $categoryId);
        if ($this->moduleMode) {
            $this->params = $this->moduleParams($this->params);
        }

        try {
            return $this->renderBlock($appId, $categoryId, $categories);
        } finally {
            $this->params = $saved;
        }
    }

    private function renderBlock(int $appId, int $categoryId, array $categories): string
    {
        $p        = $this->settings();
        $children = array_filter($categories, fn ($cat) => $cat->parent === $categoryId);
        $rawLink  = fn (int $id): string => Route::_($this->categoryLink($appId, $id, $categories), false);
        $link     = fn ($cat): string => $this->preview ? '#' : htmlspecialchars($rawLink($cat->id), ENT_QUOTES, 'UTF-8');
        $crumbs   = $this->breadcrumbSchema($appId, $categoryId, $categories, $rawLink, $p);

        if (!$children && !($p['leafSiblings'] && $categoryId > 0)) {
            return $crumbs;
        }

        // the counts of the subcategory panels too (sub_counts), else they would all read 0
        if ($p['counter'] || $p['hideEmpty'] || ($p['subCounts'] && $this->subMarkup($p) !== 'none')) {
            $this->addCounts($categories);
        }
        $children = array_filter($children, fn ($cat) => !$p['hideEmpty'] || $cat->count > 0);
        if ($children && $p['priceFrom']) {
            $this->addPricesFrom($appId, $categories);
        }
        if (!$children) {
            // Last level: the sibling bar (when enabled) instead of the list.
            return ($p['leafSiblings'] && $categoryId > 0 ? $this->renderSiblings($appId, $categoryId, $categories, $link, $p) : '') . $crumbs;
        }

        if ($p['display'] === 'tiles' && $p['popularImage']) {
            $this->addTopProductImages($appId, $categories);
        }
        $manual = $p['display'] === 'tiles' ? $this->manualImages() : [];
        $icons  = $this->categoryIcons();

        // Visible subcategories of every category: "last level" counters and the "what is inside" panels.
        $kids = [];
        foreach ($categories as $cat) {
            if ($cat->parent > 0 && (!$p['hideEmpty'] || $cat->count > 0)) {
                $kids[$cat->parent][] = $cat;
            }
        }

        $id      = 'bettercategories-' . substr(md5($appId . '-' . $categoryId . '-' . microtime()), 0, 8);
        $sizes   = $this->imageSizes($p);
        // Images of the first row load at once (they are usually the largest element in view, the LCP); the
        // others lazily. Not in the module, which may sit lower on the page. The same HTML serves every
        // device (1.10.0): the first row of the narrowest layout gets high priority, the first row of the
        // widest is not lazy.
        [$firstRow, $eagerRow] = $p['eager'] && !$this->moduleMode && !$this->preview ? $this->firstRows($p) : [0, 0];
        $items   = '';
        $count   = 0;
        $withSub = false;
        $schema  = [];
        foreach ($children as $cat) {
            $count++;
            $schema[] = ['name' => $cat->title, 'url' => $rawLink($cat->id)];

            $url   = $link($cat);
            $title = htmlspecialchars($cat->title, ENT_QUOTES, 'UTF-8');
            // "Last level only": the count is shown only on categories without visible subcategories.
            $showCount = $p['counter'] && (!$p['counterLeafOnly'] || empty($kids[$cat->id]));
            $countHtml = $showCount ? ' <span class="bettercategories-count">(' . $cat->count . ')</span>' : '';
            if ($p['priceFrom'] && $cat->priceFrom !== null) {
                $countHtml .= ' <span class="bettercategories-price">' . htmlspecialchars(sprintf($p['priceLabel'], $this->formatPrice($cat->priceFrom)), ENT_QUOTES, 'UTF-8') . '</span>';
            }

            // Panel listing the subcategories of this category ("what is inside").
            $sub = $toggle = '';
            if ($this->subMarkup($p) !== 'none' && !empty($kids[$cat->id])) {
                $withSub = true;
                [$toggle, $sub] = $this->subPanel($id . '-' . $cat->id, $cat, $kids[$cat->id], $url, $link, $p);
            }
            $liClass = $sub !== '' ? ' bettercategories-has-sub' : '';

            $icon = $icons[$cat->id] ?? '';
            if ($p['display'] !== 'tiles') {
                $items .= '<li class="bettercategories-item' . $liClass . '"><a class="bettercategories-link" href="' . $url . '">'
                    . ($p['iconText'] && $icon !== '' ? $icon : '') . $title . '</a>' . $countHtml . $toggle . $sub . '</li>';
                continue;
            }

            $image = $manual[$cat->id] ?? '';
            if ($image === '' && $p['gridboxImage']) {
                $image = (string) $cat->image;
            }
            if ($image === '' && $p['popularImage']) {
                $image = $cat->topImage;
            }
            // the icon in the picture's place: always ("instead of the picture") or where there is no picture
            $iconTile = $icon !== '' && ($p['iconTiles'] === 'replace' || ($p['iconTiles'] === 'fallback' && $image === ''));
            if ($iconTile) {
                $image = '';
            }
            // Small WebP copies (srcset) when enabled and possible; the original image otherwise.
            [$thumb, $srcset] = $this->thumbnail($image, $p);
            $src = htmlspecialchars($thumb !== '' ? $thumb : $this->imageUrl($image), ENT_QUOTES, 'UTF-8');
            $set = $srcset !== '' ? ' srcset="' . htmlspecialchars($srcset, ENT_QUOTES, 'UTF-8') . '" sizes="' . $sizes . '"' : '';

            $front = '<a class="bettercategories-link" href="' . $url . '">'
                . '<span class="bettercategories-media' . ($iconTile ? ' bettercategories-media--icon' : ($src === '' ? ' bettercategories-media--empty' : '')) . '">'
                . ($iconTile ? $icon : '')
                . ($src !== '' ? '<img src="' . $src . '"' . $set . ' alt="' . $title . '"' . ($count <= $firstRow ? ' fetchpriority="high"' : ($count <= $eagerRow ? '' : ' loading="lazy"')) . ' decoding="async">' : '')
                . ($p['hover'] === 'shine' ? '<span class="bettercategories-shine" aria-hidden="true"></span>' : '')
                . '</span>'
                . '<span class="bettercategories-caption"><span class="bettercategories-name">' . ($p['iconTiles'] === 'name' ? $icon : '') . $title . '</span>' . $countHtml . '</span>'
                . '</a>';
            // Card flip: the front (tile) and the back (subcategories) turn together; the button stays outside.
            $body = $sub !== '' && $this->subMarkup($p) === 'flip' ? $toggle . '<div class="bettercategories-card">' . $front . $sub . '</div>' : $front . $toggle . $sub;

            $items .= '<li class="bettercategories-item bettercategories-tile' . $liClass . '">' . $body . '</li>';
        }

        $classes = [
            'bettercategories',
            'bettercategories--' . $p['display'],
            'bettercategories--' . $p['orientation'],
            'bettercategories--align-' . $p['align'],
        ];
        if ($p['display'] === 'tiles') {
            $classes[] = 'bettercategories--style-' . $p['style'];
            $classes[] = 'bettercategories--shape-' . $p['shape'];
        }
        $subAttr = '';
        if ($withSub) {
            // the class of the wider screens; the script (site.js) sets the one of the width shown
            $classes[] = 'bettercategories--sub-' . $p['subMode'];
            $subAttr   = $this->subMarkup($p) === 'below' ? '' : ' data-bc-sub="' . $p['subMode'] . '" data-bc-sub-m="' . $p['subModeMobile'] . '"'
                . ($p['subTrigger'] === 'hover' ? ' data-bc-hover="1"' : '');
        }
        $p['items']   = $count;
        $p['withSub'] = $withSub;

        $heading  = $p['heading'];
        $headAttr = htmlspecialchars($heading !== '' ? $heading : 'Categories', ENT_QUOTES, 'UTF-8');

        return $this->css($id, $p)
            . '<nav id="' . $id . '" class="' . implode(' ', $classes) . '" aria-label="' . $headAttr . '"' . $subAttr . '>'
            . ($heading !== '' ? '<' . $p['headingTag'] . ' class="bettercategories-title">' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</' . $p['headingTag'] . '>' : '')
            . '<ul class="bettercategories-list">' . $items . '</ul></nav>'
            // the panels and the tile names are run by media/plg_system_bettercategories/js/site.js (one file for the page,
            // added in onAfterRender; in the preview here)
            . ($this->preview ? $this->siteScriptTag(true) : '')
            . ($p['schemaList'] && !$this->moduleMode ? $this->itemListSchema($this->listName('SUBCATS', $appId, $categoryId, $categories[$categoryId]->title ?? ''), $schema) : '')
            . $crumbs;
    }

    /**
     * Settings for the level of the category tree being shown: 0 = store home, 1 = a top category,
     * 2 = its subcategory, 3 = anything deeper. A matching "per level" row overrides the chosen keys.
     */
    private function levelParams(array $categories, int $categoryId): Registry
    {
        $rows = (array) $this->params->get('level_overrides', []);
        if (!$rows) {
            return $this->params;
        }

        $depth = 0;
        $id    = $categoryId;
        while ($id > 0 && isset($categories[$id]) && $depth < 50) {
            $depth++;
            $id = $categories[$id]->parent;
        }
        $level = (string) min($depth, 3);

        foreach ($rows as $row) {
            $row = (array) $row;
            if ((string) ($row['level'] ?? '') !== $level) {
                continue;
            }

            $params = clone $this->params;
            foreach (['heading', 'display', 'tile_style', 'orientation', 'columns', 'columns_tablet', 'columns_mobile', 'sub_mode'] as $key) {
                $value = trim((string) ($row[$key] ?? ''));
                if ($value !== '') {
                    $params->set($key, $value);
                }
            }

            return $params;
        }

        return $this->params;
    }

    /**
     * Last-level category (no subcategories): a bar with the categories next to it, the current one
     * marked, and a link back to the parent. Products below stay as Gridbox shows them.
     */
    private function renderSiblings(int $appId, int $categoryId, array $categories, callable $link, array $p): string
    {
        $parentId = $categories[$categoryId]->parent;
        $siblings = array_filter($categories, fn ($cat) => $cat->parent === $parentId
            && ($cat->id === $categoryId || !$p['hideEmpty'] || $cat->count > 0));

        $items = '';
        if ($p['leafBack']) {
            $name   = $parentId > 0 ? $categories[$parentId]->title : $this->appTitle($appId);
            $url    = $this->preview ? '#' : htmlspecialchars(Route::_($this->categoryLink($appId, $parentId, $categories), false), ENT_QUOTES, 'UTF-8');
            $items .= '<li class="bettercategories-item bettercategories-back"><a class="bettercategories-link" href="' . $url . '">'
                . '<svg viewBox="0 0 12 12" width="12" height="12" aria-hidden="true" focusable="false"><path d="M8 1.5 3.5 6 8 10.5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" fill="none"/></svg>'
                . htmlspecialchars(sprintf($p['leafBackLabel'], $name), ENT_QUOTES, 'UTF-8') . '</a></li>';
        }
        if (count($siblings) > 1) {
            foreach ($siblings as $cat) {
                $current = $cat->id === $categoryId;
                $items  .= '<li class="bettercategories-item' . ($current ? ' is-current' : '') . '"><a class="bettercategories-link" href="' . $link($cat) . '"' . ($current ? ' aria-current="page"' : '') . '>'
                    . htmlspecialchars($cat->title, ENT_QUOTES, 'UTF-8')
                    . ($p['counter'] ? ' <span class="bettercategories-count">(' . $cat->count . ')</span>' : '') . '</a></li>';
            }
        }
        if ($items === '') {
            return '';
        }

        $id      = 'bettercategories-' . substr(md5($appId . '-' . $categoryId . '-' . microtime()), 0, 8);
        $heading = count($siblings) > 1 ? $p['leafHeading'] : '';
        $label   = htmlspecialchars($p['leafHeading'] !== '' ? $p['leafHeading'] : 'Related categories', ENT_QUOTES, 'UTF-8');

        return $this->siblingsCss('#' . $id, $p)
            . '<nav id="' . $id . '" class="bettercategories bettercategories--siblings" aria-label="' . $label . '">'
            . ($heading !== '' ? '<' . $p['headingTag'] . ' class="bettercategories-title">' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</' . $p['headingTag'] . '>' : '')
            . '<ul class="bettercategories-list">' . $items . '</ul></nav>'
            // phones scroll the bar sideways: site.js brings the current category into view
            . ($this->preview ? $this->siteScriptTag(true) : '');
    }

    /** Styles of the sibling bar: chips in a wrapping row, one scrolling row on phones. */
    private function siblingsCss(string $s, array $p): string
    {
        $accent = $p['linkColor'] ?: '#1f2937';
        $pad    = $p['padSide'];
        $font   = $p['fontSize'];
        $phone  = "$s .bettercategories-list{flex-wrap:nowrap;overflow-x:auto;scroll-snap-type:x proximity;scrollbar-width:thin;padding-bottom:6px;}"
            . "$s .bettercategories-item{flex:0 0 auto;scroll-snap-align:start;}";

        $r   = [];
        $r[] = "$s,$s *,$s *::before,$s *::after{box-sizing:border-box;}";
        // width limits: Gridbox columns are flex boxes, a one-line bar would otherwise widen the page
        $r[] = "$s{width:100%;max-width:100%;min-width:0;margin:{$p['marginTop']}px 0 {$p['marginBottom']}px;padding:0 {$pad}px;text-align:start;" . ($font ? "font-size:$font;" : '') . ($p['textColor'] ? "color:{$p['textColor']};" : '') . '}';
        $r[] = "$s .bettercategories-title{margin:{$p['headTop']}px 0 " . min($p['headBottom'], 12) . 'px;font-size:' . ($p['headingSize'] ?: '1.1em') . ';text-align:inherit;' . ($p['textColor'] ? 'color:inherit;' : '') . '}';
        $r[] = "$s .bettercategories-list{list-style:none;margin:0;padding:0;display:flex;flex-wrap:wrap;gap:8px;}";
        $r[] = "$s .bettercategories-item{margin:0;padding:0;}";
        $r[] = "$s .bettercategories-link{display:inline-flex;align-items:center;gap:6px;padding:6px 14px;border-radius:999px;background:rgba(0,0,0,.05);line-height:1.3;text-decoration:none;white-space:nowrap;transition:background .2s,color .2s;"
            . ($p['linkColor'] ? "color:{$p['linkColor']};" : '') . '}';
        $r[] = "$s .bettercategories-link:hover{background:rgba(0,0,0,.1);" . ($p['hoverColor'] ? "color:{$p['hoverColor']};" : '') . '}';
        $r[] = "$s .bettercategories-count{opacity:.7;}";
        $r[] = "$s .is-current .bettercategories-link{background:$accent;color:#fff;font-weight:600;}";
        $r[] = "$s .is-current .bettercategories-count{opacity:.85;}";
        $r[] = "$s .bettercategories-back .bettercategories-link{background:transparent;padding-inline-start:2px;font-weight:600;}";
        // the back arrow points to the start of the line (right in right-to-left languages)
        $r[] = "[dir=rtl] $s .bettercategories-back svg{transform:scaleX(-1);}";
        $r[] = "$s .bettercategories-back svg{display:block;flex:0 0 auto;}";
        // phones (by the width of the screen, 1.10.0: the same HTML for every device)
        $r[] = "@media (max-width:768px){ $phone $s{padding:0 {$p['padSideMob']}px;" . ($p['fontSizeMob'] ? "font-size:{$p['fontSizeMob']};" : '') . '} }';

        return '<style>' . implode('', $r) . '</style>';
    }

    // ---------------------------------------------------------------- thumbnails

    /** "sizes" of the tile images, from the column counts per device. */
    private function imageSizes(array $p): string
    {
        $tablet = $p['colsTablet'] ?: $p['colsDesktop'];
        $mobile = $p['colsMobile'] ?: $tablet;

        return sprintf('(max-width:768px) %dvw, (max-width:1024px) %dvw, %dpx',
            (int) ceil(100 / max(1, $mobile)), (int) ceil(100 / max(1, $tablet)), (int) ceil(1280 / max(1, $p['colsDesktop'])));
    }

    /**
     * WebP copies of a local image at the tile width and twice that (for sharp screens), made once and
     * kept in media/plg_system_bettercategories/thumbs (the file name changes when the image changes).
     * Returns [src, srcset], or ['', ''] when the original should be used: thumbnails switched off,
     * an external or unreadable image, an image not larger than the tile, no WebP support, or no time
     * left in this request (then the next visit makes it).
     *
     * @return array{0: string, 1: string}
     */
    private function thumbnail(string $image, array $p): array
    {
        if (!$p['thumbs'] || trim($image) === '' || !function_exists('imagewebp')) {
            return ['', ''];
        }

        $file = $this->localImage($image);
        $info = $file !== null ? @getimagesize($file) : false;
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true) || $info[0] < 2 || $info[1] < 2) {
            return ['', ''];
        }

        $base  = ($this->preview ? rtrim(Uri::root(), '/') : Uri::root(true)) . '/' . self::THUMB_DIR . '/';
        $hash  = substr(md5($file . '|' . filemtime($file) . '|' . filesize($file) . '|' . $p['thumbQuality']), 0, 16);
        $set      = [];
        $original = false;
        foreach ([$p['thumbWidth'], $p['thumbWidth'] * 2] as $width) {
            if ($width >= $info[0]) {
                // the original is not larger than this copy would be: it serves these screens itself
                $original = true;
                break;
            }
            $name = $hash . '-' . $width . '.webp';
            if (!is_file(JPATH_ROOT . '/' . self::THUMB_DIR . '/' . $name) && !$this->makeThumbnail($file, $info, $name, $width, $p['thumbQuality'])) {
                // not made (yet): never offer a large original in its place
                break;
            }
            $set[] = [$base . $name, $width];
        }
        if (!$set) {
            return ['', ''];
        }

        $srcset = array_map(fn ($t) => $t[0] . ' ' . $t[1] . 'w', $set);
        if ($original) {
            $srcset[] = $this->imageUrl($image) . ' ' . $info[0] . 'w';
        }

        return [$set[0][0], implode(', ', $srcset)];
    }

    /**
     * MerTools speeds up every picture of the finished page itself (lighter copies, proportions, lazy loading by the place of
     * the picture on the page), after this plugin: the description then leaves its pictures to it.
     */
    public function merToolsImages(): bool
    {
        if (!PluginHelper::isEnabled('system', 'mertools')) {
            return false;
        }
        $params = new Registry(PluginHelper::getPlugin('system', 'mertools')->params ?? '');

        return (bool) (int) $params->get('speed_images', 1);
    }

    /**
     * An image of a category description: its own size and a srcset of WebP copies 800 and 1600 px wide
     * ('' when not made: thumbnails off, image not larger, external, a GIF, no time left in this request).
     *
     * @return array{0: int, 1: int, 2: string}
     */
    public function contentImage(string $image): array
    {
        $file = $this->localImage($image);
        $info = $file !== null ? @getimagesize($file) : false;
        if (!$info) {
            return [0, 0, ''];
        }
        // a GIF may be animated: a copy would keep only its first frame
        if ($info[2] === IMAGETYPE_GIF) {
            return [(int) $info[0], (int) $info[1], ''];
        }

        return [(int) $info[0], (int) $info[1], $this->thumbnail($image, ['thumbWidth' => 800] + $this->settings())[1]];
    }

    /** Absolute path of an image inside the site, or null (external URL, missing file, outside the site). */
    private function localImage(string $image): ?string
    {
        $url = HTMLHelper::cleanImageURL(trim($image))->url;
        if (preg_match('#^([a-z][a-z0-9+.-]*:)?//#i', $url)) {
            return null;
        }

        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        $root = Uri::root(true);
        if ($root !== '' && str_starts_with($path, $root . '/')) {
            $path = substr($path, strlen($root));
        }

        $site = realpath(JPATH_ROOT);
        $file = realpath(JPATH_ROOT . '/' . ltrim($path, '/'));

        return $site && $file && str_starts_with($file, $site . DIRECTORY_SEPARATOR) && is_file($file)
            && preg_match('/\.(jpe?g|png|webp|gif)$/i', $file) ? $file : null;
    }

    /** Creates one WebP thumbnail (GD); false when it cannot (memory, format, write) or time is up. */
    private function makeThumbnail(string $file, array $info, string $name, int $width, int $quality): bool
    {
        if ($this->thumbTime >= $this->thumbBudget) {
            $this->incomplete = true;

            return false;
        }
        // photos taken sideways: browsers honour the EXIF orientation, GD does not (read before decoding: the turned copy needs memory too)
        $angle  = $info[2] === IMAGETYPE_JPEG ? ([3 => 180, 6 => -90, 8 => 90][$this->jpegOrientation($file)] ?? 0) : 0;
        $across = \in_array($angle, [90, -90], true);
        $srcPx  = $info[0] * $info[1];
        $dstPx  = $width * max(1, (int) round(($across ? $info[0] / max(1, $info[1]) : $info[1] / max(1, $info[0])) * $width));
        // a hard cap also without a memory limit: a huge upload (or a very tall thumbnail) is not made inside a visitor's request
        if ($srcPx > 40000000 || $dstPx > 16000000) {
            return false;
        }
        // decoded image, its turned copy and the thumbnail (GD: about 5 bytes a pixel) must fit in the memory left to PHP
        $limit = $this->memoryLimit();
        if ($limit > 0 && memory_get_usage() + ($srcPx * ($angle !== 0 ? 2 : 1) + $dstPx) * 5 + 16 * 1048576 > $limit) {
            return false;
        }

        $t0 = hrtime(true);
        try {
            $src = match ($info[2]) {
                IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
                IMAGETYPE_PNG  => @imagecreatefrompng($file),
                IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false,
                IMAGETYPE_GIF  => @imagecreatefromgif($file),
                default        => false,
            };
            if (!$src) {
                return false;
            }

            if ($angle !== 0 && ($rotated = imagerotate($src, $angle, 0))) {
                imagedestroy($src);
                $src = $rotated;
            }

            $w      = imagesx($src);
            $h      = imagesy($src);
            $height = max(1, (int) round($h * $width / $w));
            $dst    = imagecreatetruecolor($width, $height);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $width, $height, $w, $h);

            $dir = JPATH_ROOT . '/' . self::THUMB_DIR;
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                return false;
            }
            // written under a temporary name first: a visitor never gets a half-written file
            $tmp = $dir . '/' . $name . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $ok  = @imagewebp($dst, $tmp, $quality) && @rename($tmp, $dir . '/' . $name);
            if (!$ok) {
                @unlink($tmp);
            } else {
                $this->thumbsMade++;
            }

            return $ok;
        } catch (\Throwable $e) {
            return false;
        } finally {
            $this->thumbTime += (hrtime(true) - $t0) / 1e9;
        }
    }

    /**
     * EXIF orientation of a JPEG (1 = as stored), read from the file header without the exif
     * extension, which many hosts do not have.
     */
    private function jpegOrientation(string $file): int
    {
        $data = @file_get_contents($file, false, null, 0, 131072);
        if (!is_string($data) || !str_starts_with($data, "\xFF\xD8")) {
            return 1;
        }

        $pos = 2;
        $len = strlen($data);
        while ($pos + 4 <= $len && $data[$pos] === "\xFF") {
            $marker = ord($data[$pos + 1]);
            $size   = unpack('n', substr($data, $pos + 2, 2))[1];
            if ($marker === 0xE1 && substr($data, $pos + 4, 6) === "Exif\0\0") {
                $tiff  = $pos + 10;
                $le    = substr($data, $tiff, 2) === 'II';
                $short = fn (int $o) => $o + 2 <= $len ? unpack($le ? 'v' : 'n', substr($data, $o, 2))[1] : 0;
                $long  = fn (int $o) => $o + 4 <= $len ? unpack($le ? 'V' : 'N', substr($data, $o, 4))[1] : 0;
                $ifd   = $tiff + $long($tiff + 4);
                $count = $short($ifd);
                for ($i = 0; $i < $count && $i < 200; $i++) {
                    $entry = $ifd + 2 + $i * 12;
                    if ($short($entry) === 0x0112) {
                        $value = $short($entry + 8);

                        return $value >= 1 && $value <= 8 ? $value : 1;
                    }
                }

                return 1;
            }
            if ($marker === 0xDA || $size < 2) {
                // image data starts: no EXIF block before it
                break;
            }
            $pos += 2 + $size;
        }

        return 1;
    }

    private function memoryLimit(): int
    {
        $value = trim((string) ini_get('memory_limit'));
        if ($value === '' || $value === '-1') {
            return 0;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g'     => $number * 1073741824,
            'm'     => $number * 1048576,
            'k'     => $number * 1024,
            default => $number,
        };
    }

    /**
     * The first row of tiles of the narrowest and of the widest layout (columns of the phone, tablet and
     * desktop): [high priority, not lazy].
     *
     * @return array{0: int, 1: int}
     */
    private function firstRows(array $p): array
    {
        $tablet = $p['colsTablet'] ?: $p['colsDesktop'];
        $cols   = [(int) $p['colsDesktop'], (int) $tablet, (int) ($p['colsMobile'] ?: $tablet)];

        return [max(1, min($cols)), max(1, max($cols))];
    }

    /**
     * The markup of the subcategory panels, for both modes (wider screens, phones): "none" (no panels),
     * "below" (lists under the categories, no button), "flip" (a card that turns, when either mode flips),
     * else "toggle" (a button and a panel). CSS shows each mode at its widths (subCss()).
     */
    private function subMarkup(array $p): string
    {
        $modes = array_unique([$p['subMode'], $p['subModeMobile'] ?? $p['subMode']]);
        if ($modes === ['none']) {
            return 'none';
        }
        if (!array_diff($modes, ['none', 'below'])) {
            return 'below';
        }

        return \in_array('flip', $modes, true) ? 'flip' : 'toggle';
    }

    // ---------------------------------------------------------------- module

    /** @var array<string, string> settings chosen in the module (empty = plugin setting) */
    private array $moduleOverrides = [];

    /**
     * mod_bettercategories: renders the list of one category (or the store home) anywhere on the site,
     * with the plugin's styles and the module's own overrides. Event arguments: app, category,
     * module (id), overrides; the HTML is returned in the "html" argument.
     */
    public function onModule($event): void
    {
        $app = $this->getApplication();
        if (!$app->isClient('site') || !method_exists($event, 'getArgument')) {
            return;
        }

        $this->params = $this->savedParams() ?? $this->params;
        $categoryId   = max(0, (int) $event->getArgument('category', 0));
        $appId        = max(0, (int) $event->getArgument('app', 0));
        $overrides    = array_filter(array_map('strval', (array) $event->getArgument('overrides', [])), fn ($v) => trim($v) !== '');
        // 1.11.0: the module as the store menu (mega menu) instead of a list
        $menu         = (array) $event->getArgument('menu', []);
        $html         = '';

        try {
            if ($categoryId > 0) {
                $db    = $this->db();
                $query = $db->createQuery()
                    ->select($db->quoteName('app_id'))
                    ->from($db->quoteName('#__gridbox_categories'))
                    ->where($db->quoteName('id') . ' = ' . $categoryId);
                $appId = (int) $db->setQuery($query)->loadResult();
            }
            if ($appId <= 0) {
                $appId = $this->previewApp();
            }
            // the module shows a store only to whom Gridbox shows it (published, of the page's language, the visitor's access)
            if ($appId <= 0 || !ComponentHelper::isEnabled('com_gridbox') || !$this->isEnabledApp($appId) || !$this->appVisible($appId)) {
                return;
            }

            $this->moduleMode      = true;
            $this->moduleOverrides = $overrides;
            $minutes               = max(0, min(1440, (int) $this->params->get('cache_time', 15)));
            if ($menu) {
                $this->loadLanguage();
                $menu = $this->menuOptions($menu);
                $make = fn () => $this->renderMenu($appId, $categoryId, $menu);
                $key  = $this->cacheKey(['menu', md5(json_encode($this->params->toArray())), json_encode($menu), $appId, $categoryId, $this->scheduleStamp($appId),
                    $this->getApplication()->getLanguage()->getTag()]);
                $html = $minutes > 0 ? $this->cached($key, $minutes, $make)[0] : $make();
            } elseif ($minutes > 0) {
                $key    = $this->cacheKey(['module', md5(json_encode($this->params->toArray())), json_encode($overrides), $appId, $categoryId, $this->scheduleStamp($appId)]);
                [$html] = $this->cached($key, $minutes, fn () => $this->render($appId, $categoryId));
            } else {
                $html = $this->render($appId, $categoryId);
            }
        } catch (\Throwable $e) {
            $this->logError($e);
            $html = '';
        } finally {
            $this->moduleMode      = false;
            $this->moduleOverrides = [];
        }

        // a kept block carries the ids it was made with: two modules on one page (or the same one twice) would share them, and
        // the script of the second would work the first; every insertion gets ids of its own (its styles, panels and script follow)
        // (the store menu too: bettercategories-menu-<8>, its panel and subcategory ids follow; 1.11.0)
        if ($html !== '' && preg_match_all('/\bbettercategories-(?:menu-)?[0-9a-f]{8}(?![0-9a-z_])/', $html, $found)) {
            $fresh = [];
            foreach (array_unique($found[0]) as $old) {
                $fresh[$old] = (str_starts_with($old, 'bettercategories-menu-') ? 'bettercategories-menu-' : 'bettercategories-') . bin2hex(random_bytes(4));
            }
            $html = strtr($html, $fresh);
        }

        $event->setArgument('html', $html);
    }

    /** Module overrides on top of the plugin settings; the module never hides products or adds structured data. */
    private function moduleParams(Registry $base): Registry
    {
        $params = clone $base;
        foreach (['heading', 'display', 'tile_style', 'orientation', 'columns', 'columns_tablet', 'columns_mobile', 'sub_mode', 'price_from'] as $key) {
            if (isset($this->moduleOverrides[$key])) {
                $params->set($key, $this->moduleOverrides[$key]);
            }
        }
        $params->set('hide_products', 0);
        $params->set('leaf_siblings', 0);

        return $params;
    }

    // ---------------------------------------------------------------- store menu (1.11.0)

    /** The options of the store menu from the module, each checked (see Menu\MegaMenu). */
    private function menuOptions(array $in): array
    {
        $pick = fn (string $key, array $allowed, string $default): string => in_array((string) ($in[$key] ?? ''), $allowed, true) ? (string) $in[$key] : $default;

        return [
            'style'   => $pick('style', MegaMenu::STYLES, 'button'),
            'label'   => mb_substr(trim((string) ($in['label'] ?? '')), 0, 60),
            'depth'   => (int) $pick('depth', ['2', '3'], '3'),
            'images'  => $pick('images', ['none', 'groups', 'all'], 'groups'),
            'counts'  => (int) (bool) ($in['counts'] ?? 1),
            'price'   => (int) (bool) ($in['price'] ?? 0),
            'columns' => max(2, min(6, (int) ($in['columns'] ?? 4))),
            'leaves'  => max(0, min(50, (int) ($in['leaves'] ?? 6))),
            'trigger' => $pick('trigger', ['hover', 'click'], 'hover'),
            'accent'  => $this->cssColor((string) ($in['accent'] ?? '')),
        ];
    }

    /**
     * The store menu of a store (or of one category, its subcategories as the top level): the nodes for
     * Menu\MegaMenu with what the list shows elsewhere — the links Gridbox makes, the counts of each product once,
     * the prices "from", the category images (own, Gridbox's, of the most viewed product) as small WebP copies.
     * Empty categories are left out when the list leaves them out.
     */
    private function renderMenu(int $appId, int $rootId, array $o): string
    {
        $categories = $this->loadCategories($appId);
        if (!$categories || ($rootId > 0 && !isset($categories[$rootId]))) {
            return '';
        }
        $p = $this->settings();
        $this->addCounts($categories);
        if ($o['price']) {
            $this->addPricesFrom($appId, $categories);
        }
        if ($o['images'] !== 'none' && $p['popularImage']) {
            $this->addTopProductImages($appId, $categories);
        }
        $manual = $o['images'] !== 'none' ? $this->manualImages() : [];
        $icons  = $o['images'] !== 'none' ? $this->categoryIcons() : [];
        $kids   = [];
        foreach ($categories as $cat) {
            if (!$p['hideEmpty'] || $cat->count > 0) {
                $kids[$cat->parent][] = $cat;
            }
        }
        // small copies: 96 px (and 192 px for sharp screens) for an image shown at 48 px
        $thumbP = ['thumbWidth' => 96] + $p;
        $node   = function ($cat, int $level) use (&$node, $appId, $categories, $kids, $manual, $icons, $p, $thumbP, $o): array {
            $image = '';
            $img   = null;
            if ($o['images'] !== 'none' && ($level === 2 || $o['images'] === 'all')) {
                $image = $manual[$cat->id] ?? '';
                if ($image === '' && $p['gridboxImage']) {
                    $image = (string) $cat->image;
                }
                if ($image === '' && $p['popularImage']) {
                    $image = (string) $cat->topImage;
                }
                if ($image !== '') {
                    [$thumb, $srcset] = $this->thumbnail($image, $thumbP);
                    $img = ['src' => $thumb !== '' ? $thumb : $this->imageUrl($image), 'srcset' => $srcset];
                }
            }

            return [
                'title'    => (string) $cat->title,
                'url'      => Route::_($this->categoryLink($appId, $cat->id, $categories), false),
                'count'    => (int) $cat->count,
                'price'    => $o['price'] && $cat->priceFrom !== null ? sprintf($p['priceLabel'], $this->formatPrice($cat->priceFrom)) : '',
                'img'      => $img,
                'icon'     => $icons[$cat->id] ?? '',
                'children' => $level < $o['depth'] ? array_map(fn ($child) => $node($child, $level + 1), $kids[$cat->id] ?? []) : [],
            ];
        };
        $nodes = array_map(fn ($cat) => $node($cat, 1), $kids[$rootId] ?? []);

        $text  = fn (string $key, string $default): string => ($t = Text::_('PLG_SYSTEM_BETTERCATEGORIES_MENU_' . $key)) !== 'PLG_SYSTEM_BETTERCATEGORIES_MENU_' . $key ? $t : $default;
        $menu  = new MegaMenu($o, [
            'label' => $o['label'] !== '' ? $o['label'] : $text('LABEL', 'Categories'),
            'all'   => $this->printfLabel($text('ALL', 'All in %s'), 'All in %s', 's'),
            'more'  => $text('MORE', 'More…'),
            'back'  => $text('BACK', 'Back'),
            'close' => $text('CLOSE', 'Close'),
            'open'  => $this->printfLabel($text('OPEN', 'Subcategories of %s'), 'Subcategories of %s', 's'),
        ]);

        return $menu->render('bettercategories-menu-' . substr(md5($appId . '-' . $rootId . '-' . json_encode($o)), 0, 8), $nodes);
    }

    // ---------------------------------------------------------------- price "from"

    /**
     * Lowest price of the visible products in every category subtree: the sale price when set (or the
     * price after an active store sale, as Gridbox calculates it), including product variations.
     * Products without a price ("price on request") are left out.
     */
    private function addPricesFrom(int $appId, array $categories): void
    {
        $db    = $this->db();
        $query = $this->visibleProductsQuery()
            ->select(['p.id', 'p.page_category', 'd.price', 'd.sale_price', 'd.variations'])
            ->innerJoin($db->quoteName('#__gridbox_store_product_data', 'd') . ' ON d.product_id = p.id')
            ->where('p.app_id = ' . $appId);

        try {
            $products = $db->setQuery($query)->loadObjectList() ?: [];
        } catch (\Throwable $e) {
            return;
        }
        if (!$products) {
            return;
        }

        // additional categories of the products
        $ids    = implode(',', array_map(fn ($row) => (int) $row->id, $products));
        $mapped = [];
        try {
            $query = $db->createQuery()
                ->select(['page_id', 'category_id'])
                ->from($db->quoteName('#__gridbox_category_page_map'))
                ->where('page_id IN (' . $ids . ')');
            foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row) {
                $mapped[(int) $row->page_id][] = (int) $row->category_id;
            }
        } catch (\Throwable $e) {
        }

        $sales = $this->activeSales();
        foreach ($products as $product) {
            $id   = (int) $product->id;
            $cats = array_unique(array_merge([(int) $product->page_category], $mapped[$id] ?? []));
            // store sales on categories apply to the product's own category and its parents, not to the
            // categories it is only mapped to (Gridbox: BaseHelper::getCategoryId)
            $saleCats = $sales ? $this->categoryPath((int) $product->page_category) : [];

            $candidates = [['', (string) $product->price, (string) $product->sale_price]];
            $variations = json_decode((string) $product->variations);
            if (is_object($variations)) {
                foreach ($variations as $key => $variation) {
                    if (is_object($variation)) {
                        $candidates[] = [(string) $key, (string) ($variation->price ?? ''), (string) ($variation->sale_price ?? '')];
                    }
                }
            }

            $min = null;
            foreach ($candidates as [$variation, $price, $sale]) {
                if (!is_numeric($price) || (float) $price <= 0) {
                    continue;
                }
                $value = is_numeric($sale) ? (float) $sale : $this->salePrice($sales, (float) $price, $id, $variation, $saleCats);
                if ($value > 0 && ($min === null || $value < $min)) {
                    $min = $value;
                }
            }
            if ($min === null) {
                continue;
            }

            foreach ($cats as $categoryId) {
                $this->walkUp($categories, $categoryId, function ($cat) use ($min) {
                    if ($cat->priceFrom === null || $min < $cat->priceFrom) {
                        $cat->priceFrom = $min;
                    }
                });
            }
        }
    }

    /** Price after the first store sale that applies (Gridbox's own rule order). */
    public function salePrice(array $sales, float $price, int $productId, string $variation, array $categories): float
    {
        foreach ($sales as $sale) {
            if (empty($sale->discount)) {
                continue;
            }
            $applies = match ((string) $sale->applies_to) {
                '*'        => true,
                'category' => (bool) array_intersect_key($sale->catSet, array_flip($categories)),
                'product'  => isset($sale->prodSet[$productId . '|' . $variation]),
                default    => false,
            };
            if ($applies) {
                $result = $price - ($sale->unit === '%' ? $price * ((float) $sale->discount / 100) : (float) $sale->discount);
                // Gridbox 2 takes the first applicable sale (lowest id), Gridbox 3 the last one (DiscountCalculator::calculate)
                if (!$this->gridbox3()) {
                    return $result;
                }
            }
        }

        return $result ?? $price;
    }

    /** Now in the site's time zone: Gridbox stores and compares publishing dates in it (DateHelper::make()). */
    private function siteNow(): string
    {
        try {
            $zone = new \DateTimeZone((string) $this->getApplication()->get('offset', 'UTC') ?: 'UTC');
        } catch (\Throwable $e) {
            $zone = new \DateTimeZone('UTC');
        }

        return (new \DateTime('now', $zone))->format('Y-m-d H:i:s');
    }

    /** Today in the site's time zone (the day of the statistics, as Better Search counts its searches). */
    public function siteDay(): string
    {
        return substr($this->siteNow(), 0, 10);
    }

    /**
     * 1.11.0: the statistics of the filters as a section of Better Search's e-mail report. Better Search
     * (1.11.0 and later) asks with onBetterSearchReport: arguments from, to (the period, days Y-m-d, to
     * excluded), ui (its escaping, number and style helpers); the section is added to the "sections" list.
     */
    public function onBetterSearchReport($event): void
    {
        if (!method_exists($event, 'getArgument')) {
            return;
        }
        try {
            $this->params = $this->savedParams() ?? $this->params;
            if (!$this->params->get('filters_enabled', 0) || !$this->params->get('filter_stats', 1) || !$this->params->get('filter_stats_report', 1)) {
                return;
            }
            $from = (string) $event->getArgument('from', '');
            $to   = (string) $event->getArgument('to', '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
                return;
            }
            $this->loadLanguage();
            $limit   = max(5, min(25, (int) $event->getArgument('limit', 10)));
            $summary = Stats::summary($this->db(), $from, $to, $limit);
            $html    = Stats::reportHtml($summary, (array) $event->getArgument('ui', []),
                fn (string $key) => html_entity_decode(Text::_('PLG_SYSTEM_BETTERCATEGORIES_STATS_' . $key), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $sections   = (array) $event->getArgument('sections', []);
            $sections[] = $html;
            $event->setArgument('sections', $sections);
        } catch (\Throwable $e) {
            $this->logError($e);
        }
    }

    /**
     * The latest scheduled change that has already happened: a store sale starting or ending, a
     * product appearing (created date) or ending. Part of the cache key, so a cached list does not
     * outlive such a change (prices "from", counts).
     */
    public function scheduleStamp(int $appId): string
    {
        if (isset($this->stamps[$appId])) {
            return $this->stamps[$appId];
        }
        try {
            $db   = $this->db();
            $now  = $db->quote($this->siteNow());
            $null = $db->quote($db->getNullDate());
            $max  = fn (string $column, string $table, string $where) => '(SELECT MAX(' . $column . ') FROM ' . $db->quoteName($table)
                . ' WHERE ' . $column . ' <= ' . $now . ' AND ' . $column . ' <> ' . $null . $where . ')';
            $app  = ' AND app_id = ' . $appId;
            $db->setQuery('SELECT CONCAT_WS(\'|\', ' . implode(', ', [
                $max('publish_up', '#__gridbox_store_sales', ''),
                $max('publish_down', '#__gridbox_store_sales', ''),
                $max('created', '#__gridbox_pages', $app),
                $max('end_publishing', '#__gridbox_pages', $app),
            ]) . ')');

            return $this->stamps[$appId] = (string) $db->loadResult();
        } catch (\Throwable $e) {
            return $this->stamps[$appId] = '';
        }
    }

    private function categoryInApp(int $categoryId, int $appId): bool
    {
        try {
            $db    = $this->db();
            $query = $db->createQuery()
                ->select('1')
                ->from($db->quoteName('#__gridbox_categories'))
                ->where($db->quoteName('id') . ' = ' . $categoryId)
                ->where($db->quoteName('app_id') . ' = ' . $appId);

            return (bool) $db->setQuery($query, 0, 1)->loadResult();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The category and all its parents, from every category of the site (published or not, as Gridbox reads them). */
    public function categoryPath(int $id): array
    {
        if ($this->parents === null) {
            $this->parents = [];
            try {
                $db    = $this->db();
                $query = $db->createQuery()->select(['id', 'parent'])->from($db->quoteName('#__gridbox_categories'));
                foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row) {
                    $this->parents[(int) $row->id] = (int) $row->parent;
                }
            } catch (\Throwable $e) {
            }
        }
        $path = [$id];
        while (($id = $this->parents[$id] ?? 0) > 0 && !in_array($id, $path, true) && count($path) < 50) {
            $path[] = $id;
        }

        return $path;
    }

    /** Store sales active now for the visitor's access levels (lowest id first), with indexed product/category maps. */
    public function activeSales(): array
    {
        if ($this->sales !== null) {
            return $this->sales;
        }
        $this->sales = [];
        try {
            $db    = $this->db();
            $now   = $db->quote($this->siteNow());
            $null  = $db->quote($db->getNullDate());
            $query = $db->createQuery()
                ->select('*')
                ->from($db->quoteName('#__gridbox_store_sales'))
                ->where('published = 1')
                ->where('(publish_down = ' . $null . ' OR publish_down IS NULL OR publish_down >= ' . $now . ')')
                ->where('(publish_up = ' . $null . ' OR publish_up IS NULL OR publish_up <= ' . $now . ')')
                ->where('access IN (' . implode(',', $this->viewLevels()) . ')')
                ->order('id ASC');
            $sales = $db->setQuery($query)->loadObjectList('id') ?: [];
            if ($sales) {
                // the maps of all sales in one query
                foreach ($sales as $sale) {
                    $sale->catSet  = [];
                    $sale->prodSet = [];
                }
                $query = $db->createQuery()
                    ->select(['sale_id', 'item_id', 'variation'])
                    ->from($db->quoteName('#__gridbox_store_sales_map'))
                    ->where('sale_id IN (' . implode(',', array_map('intval', array_keys($sales))) . ')');
                foreach ($db->setQuery($query)->loadObjectList() ?: [] as $m) {
                    if ($sale = $sales[(int) $m->sale_id] ?? null) {
                        $sale->catSet[(int) $m->item_id] = true;
                        $sale->prodSet[(int) $m->item_id . '|' . (string) $m->variation] = true;
                    }
                }
            }
            $this->sales = array_values($sales);
        } catch (\Throwable $e) {
            $this->sales = [];
        }

        return $this->sales;
    }

    /** The store currency the visitor sees (default, the language's, or the one picked in the currency switcher). */
    public function storeCurrency(): ?object
    {
        if ($this->currency !== false) {
            return $this->currency;
        }
        $this->currency = null;

        // Gridbox 3 keeps the currencies in a table of their own (the list of the store settings only fed its
        // one-time migration); before that migration, and in Gridbox 2, the store settings
        $list = [];
        $auto = false;
        if ($this->gridbox3()) {
            try {
                $db   = $this->db();
                $list = $db->setQuery($db->createQuery()
                    ->select('*')
                    ->from($db->quoteName('#__gridbox_store_currencies'))
                    ->where('published = 1')
                    ->order('id ASC'))->loadObjectList() ?: [];
                $auto = !empty(json_decode((string) $this->apiKey('currency_settings'))->auto);
            } catch (\Throwable $e) {
                $list = [];
            }
        }
        $store = null;
        if (!$list) {
            try {
                $store = json_decode((string) $this->apiKey('store'));
            } catch (\Throwable $e) {
                return null;
            }
            if (!is_object($store)) {
                return null;
            }
            $list = is_object($store->currencies ?? null) ? array_values(array_filter((array) ($store->currencies->list ?? []), 'is_object')) : [];
            $auto = !empty($store->currencies->auto);
        }

        // the same choice as Gridbox (StoreHelper::setCurrency, Gridbox 3 Currencies::get): the default currency, the
        // first one of the page language (only with Associations on), the first one matching the switcher cookie
        $default  = null;
        foreach ($list as $item) {
            if (!empty($item->default)) {
                $default = $item;
                break;
            }
        }
        $currency = $default;
        if (Associations::isEnabled()) {
            $lang = $this->getApplication()->getLanguage()->getTag();
            foreach ($list as $item) {
                if (($item->language ?? '') === $lang) {
                    $currency = $item;
                    break;
                }
            }
        }
        $code = $this->getApplication()->getInput()->cookie->getString('gridbox-currency', '');
        if ($code !== '') {
            foreach ($list as $item) {
                if ((string) ($item->code ?? '') === $code) {
                    $currency = $item;
                    break;
                }
            }
        }

        $this->currency = $currency ?? (is_object($store->currency ?? null) ? $store->currency : null);

        // with automatic exchange rates Gridbox replaces the rate of every non-default currency with the
        // fetched one (Gridbox 3 only while the exchange rates service has a key)
        if ($this->currency && $this->currency !== $default && $auto && isset($this->currency->code)) {
            try {
                if ($this->gridbox3() && trim((string) $this->apiKey('exchangerates', true)) === '') {
                    return $this->currency;
                }
                $rates = json_decode((string) $this->apiKey('exchangerates_data'));
                $rate  = $rates->rates->{$this->currency->code} ?? null;
                if (is_numeric($rate) && (float) $rate > 0) {
                    $this->currency       = clone $this->currency;
                    $this->currency->rate = (float) $rate;
                }
            } catch (\Throwable $e) {
            }
        }

        return $this->currency;
    }

    /** Settings of a Gridbox service (#__gridbox_api); $published: only a published one (the column is new in Gridbox 3). */
    private function apiKey(string $service, bool $published = false): ?string
    {
        $db    = $this->db();
        $query = $db->createQuery()
            ->select($db->quoteName('key'))
            ->from($db->quoteName('#__gridbox_api'))
            ->where($db->quoteName('service') . ' = ' . $db->quote($service));
        if ($published) {
            $query->where('published = 1');
        }

        return $db->setQuery($query)->loadResult();
    }

    /**
     * Gridbox 3 or later, by the version Joomla keeps for the component: its rules for sales and currencies
     * differ from Gridbox 2's and cannot be seen in the page. Unknown = Gridbox 2's rules, as before.
     */
    public function gridbox3(): bool
    {
        if ($this->gridbox3 === null) {
            try {
                $db       = $this->db();
                $manifest = json_decode((string) $db->setQuery($db->createQuery()
                    ->select($db->quoteName('manifest_cache'))
                    ->from($db->quoteName('#__extensions'))
                    ->where($db->quoteName('element') . ' = ' . $db->quote('com_gridbox'))
                    ->where($db->quoteName('type') . ' = ' . $db->quote('component')))->loadResult());
                $this->gridbox3 = version_compare((string) ($manifest->version ?? '0'), '3', '>=');
            } catch (\Throwable $e) {
                $this->gridbox3 = false;
            }
        }

        return $this->gridbox3;
    }

    /** A price in the store's format: rate, decimals, separators and symbol position as Gridbox shows them. */
    private function formatPrice(float $price): string
    {
        $c        = $this->storeCurrency();
        $decimals = max(0, min(4, (int) ($c->decimals ?? 2)));
        $rate     = (float) ($c->rate ?? 1) ?: 1.0;
        $number   = number_format(round($price * $rate, $decimals), $decimals, (string) ($c->separator ?? '.'), (string) ($c->thousand ?? ' '));
        $symbol   = trim((string) ($c->symbol ?? ''));
        if ($symbol === '') {
            return $number;
        }

        return ($c->position ?? '') === 'left-currency-position' ? $symbol . "\u{00A0}" . $number : $number . "\u{00A0}" . $symbol;
    }

    // ---------------------------------------------------------------- administrator tools

    /** Names of the plugin settings (top-level form fields, without display-only fields). */
    /** The default value of every setting of the manifest (the ones the plugin uses while a setting was never saved). */
    private function defaultParams(): array
    {
        $xml = @simplexml_load_file(JPATH_PLUGINS . '/system/bettercategories/bettercategories.xml');
        $out = [];
        foreach ($xml ? ($xml->xpath('/extension/config/fields/fieldset/field[@default]') ?: []) : [] as $field) {
            if ((string) $field['name'] !== '') {
                $out[(string) $field['name']] = (string) $field['default'];
            }
        }

        return $out;
    }

    /** Settings whose value is a list (rows, checkboxes, multiple choices); every other one is a single value. */
    private function listKeys(): array
    {
        $xml  = @simplexml_load_file(JPATH_PLUGINS . '/system/bettercategories/bettercategories.xml');
        $keys = [];
        foreach ($xml ? ($xml->xpath('/extension/config/fields/fieldset/field') ?: []) : [] as $field) {
            if (in_array(strtolower((string) $field['type']), ['subform', 'checkboxes'], true) || (string) $field['multiple'] === 'true') {
                $keys[] = (string) $field['name'];
            }
        }

        return $keys;
    }

    private function settingKeys(): array
    {
        $xml = @simplexml_load_file(JPATH_PLUGINS . '/system/bettercategories/bettercategories.xml');
        if (!$xml) {
            return [];
        }
        $keys = [];
        foreach ($xml->xpath('/extension/config/fields/fieldset/field') ?: [] as $field) {
            $type = strtolower((string) $field['type']);
            if (!in_array($type, ['note', 'spacer', 'bcpreview', 'bctools', 'bcstatus'], true) && (string) $field['name'] !== '') {
                $keys[] = (string) $field['name'];
            }
        }

        return $keys;
    }

    /**
     * Export: the settings currently in the form (saved or not) as a JSON file. "styles" leaves out the
     * site-specific ones (store IDs, element ID, category images), so the file fits another site.
     */
    private function exportSettings(string $scope): array
    {
        $scope  = $scope === 'styles' ? 'styles' : 'all';
        $values = $this->params->toArray();
        $params = [];
        foreach ($this->settingKeys() as $key) {
            if (array_key_exists($key, $values) && !($scope === 'styles' && in_array($key, self::SITE_KEYS, true))) {
                $params[$key] = $values[$key];
            }
        }

        return [
            'name' => 'better-categories-' . ($scope === 'styles' ? 'styles' : 'settings') . '-' . gmdate('Y-m-d') . '.json',
            'file' => [
                'extension' => 'plg_system_bettercategories',
                'version'   => self::VERSION,
                'scope'     => $scope,
                'exported'  => gmdate('c'),
                'params'    => $params,
            ],
        ];
    }

    /**
     * Import a settings file into the saved plugin settings. Only known settings are taken, values are
     * plain text or nested lists; "styles" keeps this site's store IDs, element ID and category images.
     */
    private function importSettings(): array
    {
        $app = $this->getApplication();
        if (!$app->getIdentity()?->authorise('core.edit', 'com_plugins')) {
            return ['error' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_NOT_ALLOWED_EDIT')];
        }

        $raw = (string) $app->getInput()->post->getRaw('data', '');
        if ($raw === '' || strlen($raw) > 262144) {
            return ['error' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_IMPORT_SIZE')];
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || ($data['extension'] ?? '') !== 'plg_system_bettercategories' || !is_array($data['params'] ?? null)) {
            return ['error' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_IMPORT_FILE')];
        }

        $scope = $app->getInput()->post->getCmd('scope', 'all');
        if ($scope === 'filters') {
            return $this->importFilters($data['params']['filters_list'] ?? null);
        }
        $stylesOnly = $scope === 'styles';
        $known      = $this->settingKeys();
        $lists      = $this->listKeys();
        $params     = $this->readSavedParams() ?? new Registry();
        $imported   = 0;
        $ignored    = [];
        foreach ($data['params'] as $key => $value) {
            $key = (string) $key;
            if (!in_array($key, $known, true) || ($stylesOnly && in_array($key, self::SITE_KEYS, true))) {
                $ignored[] = $key;
                continue;
            }
            $clean = $this->cleanValue($value, 0);
            // a list where the setting is one value (or the reverse) would break the pages that read it
            if ($clean === null || is_array($clean) !== in_array($key, $lists, true)) {
                $ignored[] = $key;
                continue;
            }
            $params->set($key, $clean);
            $imported++;
        }
        if ($imported === 0) {
            return ['error' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_IMPORT_EMPTY')];
        }

        $db    = $this->db();
        $query = $db->createQuery()
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = ' . $db->quote($params->toString()))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('bettercategories'));
        $db->setQuery($query)->execute();
        $this->cleanCaches();

        return ['ok' => true, 'imported' => $imported, 'ignored' => array_slice($ignored, 0, 50), 'version' => (string) ($data['version'] ?? '')];
    }

    /**
     * The filters of a settings file added to the saved ones (the other settings and filters stay): a
     * filter with the same "Name in the address" as a saved one replaces it, the others are added at
     * the end — at the start with "first": "1", or right after another filter with "after": "<its name>". A row {"key": "…", "remove": "1"} removes the saved
     * filter of that name. Categories may be given by their address ("categories_path",
     * "exclude_path": "srhvacr/hvacr/analizatory-spalin") — the IDs differ from site to site; a row
     * whose categories are not found on this site is left out (it would show everywhere). Filters are
     * switched on.
     */
    private function importFilters($rows): array
    {
        if (!is_array($rows) || !$rows) {
            return ['error' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_IMPORT_NO_FILTERS')];
        }
        $params = $this->readSavedParams() ?? new Registry();
        $list   = $params->get('filters_list');
        $list   = is_object($list) ? (array) json_decode(json_encode($list), true) : (is_array($list) ? $list : []);
        $next   = 0;
        $byKey  = [];
        foreach ($list as $name => $row) {
            if (preg_match('/^filters_list(\d+)$/', (string) $name, $m)) {
                $next = max($next, (int) $m[1] + 1);
            }
            $key = is_array($row) ? trim((string) ($row['key'] ?? '')) : '';
            if ($key !== '') {
                $byKey[$key] = (string) $name;
            }
        }
        $added    = 0;
        $replaced = 0;
        $removed  = 0;
        $missing  = [];
        $paths    = null;
        foreach (array_values($rows) as $row) {
            $row = $this->cleanValue($row, 1);
            if (!is_array($row)) {
                continue;
            }
            foreach (['categories_path' => 'categories', 'exclude_path' => 'exclude'] as $from => $to) {
                if (!isset($row[$from])) {
                    continue;
                }
                $paths ??= $this->categoryPaths();
                $ids    = [];
                $lost   = [];
                foreach (is_array($row[$from]) ? $row[$from] : explode(',', (string) $row[$from]) as $path) {
                    $path = trim(strtolower((string) $path), " /\t\n\r");
                    if ($path === '') {
                        continue;
                    }
                    $found = array_keys(array_filter($paths, fn ($p) => $p === $path || str_ends_with($p, '/' . $path)));
                    $found ? array_push($ids, ...$found) : $lost[] = $path;
                }
                unset($row[$from]);
                if ($lost && $to === 'categories') {
                    // limited to categories this site does not have: left out rather than shown everywhere
                    array_push($missing, ...$lost);
                    continue 2;
                }
                $row[$to] = array_values(array_unique(array_map('strval', $ids)));
            }
            $key = trim((string) ($row['key'] ?? ''));
            if (!empty($row['remove']) && (string) $row['remove'] !== '0') {
                if ($key !== '' && isset($byKey[$key])) {
                    unset($list[$byKey[$key]], $byKey[$key]);
                    $removed++;
                }
                continue;
            }
            if (!in_array((string) ($row['type'] ?? ''), ['price', 'field', 'param', 'feature', 'sale', 'stock'], true)) {
                continue;
            }
            $first = !empty($row['first']) && (string) $row['first'] !== '0';
            $after = trim((string) ($row['after'] ?? ''));
            unset($row['first'], $row['remove'], $row['after']);
            if ($key !== '' && isset($byKey[$key])) {
                $list[$byKey[$key]] = $row;
                $replaced++;
            } else {
                $name = 'filters_list' . $next++;
                if ($after !== '' && isset($byKey[$after])) {
                    // right after the filter of that name (e.g. a price filter after the manufacturer)
                    $at   = array_search($byKey[$after], array_keys($list), true) + 1;
                    $list = array_slice($list, 0, $at, true) + [$name => $row] + array_slice($list, $at, null, true);
                } else {
                    $list = $first ? [$name => $row] + $list : $list + [$name => $row];
                }
                if ($key !== '') {
                    $byKey[$key] = $name;
                }
                $added++;
            }
        }
        if ($added + $replaced + $removed === 0) {
            return ['error' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_IMPORT_NO_FILTERS') . ($missing ? ' ' . Text::sprintf('PLG_SYSTEM_BETTERCATEGORIES_TOOLS_IMPORT_FILTERS_MISSING', implode(', ', $missing)) : '')];
        }
        $params->set('filters_list', $list);
        $params->set('filters_enabled', '1');

        $db    = $this->db();
        $query = $db->createQuery()
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = ' . $db->quote($params->toString()))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('bettercategories'));
        $db->setQuery($query)->execute();
        $this->cleanCaches();

        return ['ok' => true, 'added' => $added, 'replaced' => $replaced, 'removed' => $removed,
            'missing' => $missing ? Text::sprintf('PLG_SYSTEM_BETTERCATEGORIES_TOOLS_IMPORT_FILTERS_MISSING', implode(', ', array_unique($missing))) : ''];
    }

    /**
     * The address of every store category, by its aliases from the top: id => "srhvacr/hvacr/analizatory-spalin"
     * (all store apps; unpublished ones too, so a filter can be set up before a category goes live).
     *
     * @return array<int, string>
     */
    private function categoryPaths(): array
    {
        $db    = $this->db();
        $query = $db->createQuery()
            ->select($db->quoteName(['c.id', 'c.parent', 'c.alias']))
            ->from($db->quoteName('#__gridbox_categories', 'c'))
            ->join('INNER', $db->quoteName('#__gridbox_app', 'a'), $db->quoteName('a.id') . ' = ' . $db->quoteName('c.app_id'))
            ->where($db->quoteName('a.type') . ' = ' . $db->quote('products'));
        $rows = [];
        foreach ($db->setQuery($query)->loadObjectList() ?: [] as $r) {
            $rows[(int) $r->id] = [(int) $r->parent, strtolower((string) $r->alias)];
        }
        $paths = [];
        foreach ($rows as $id => [$parent, $alias]) {
            $chain = [$alias];
            for ($p = $parent, $guard = 0; $p > 0 && isset($rows[$p]) && $guard < 50; $guard++) {
                array_unshift($chain, $rows[$p][1]);
                $p = $rows[$p][0];
            }
            $paths[$id] = implode('/', $chain);
        }

        return $paths;
    }

    /**
     * All settings back to the defaults of the settings form (the values of a fresh installation);
     * with $keepSite this site's store IDs, element IDs, category images and filters stay.
     */
    private function resetSettings(bool $keepSite): array
    {
        $xml = @simplexml_load_file(JPATH_PLUGINS . '/system/bettercategories/bettercategories.xml');
        if (!$xml) {
            return ['error' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_GENERIC')];
        }
        $defaults = [];
        foreach ($xml->xpath('/extension/config/fields/fieldset/field') ?: [] as $field) {
            $type = strtolower((string) $field['type']);
            $name = (string) $field['name'];
            if ($name === '' || in_array($type, ['note', 'spacer', 'bcpreview', 'bctools', 'bcstatus'], true)) {
                continue;
            }
            $defaults[$name] = $type === 'subform' ? [] : (string) ($field['default'] ?? '');
        }
        if ($keepSite) {
            $saved = ($this->readSavedParams() ?? new Registry())->toArray();
            foreach (self::SITE_KEYS as $key) {
                if (array_key_exists($key, $saved)) {
                    $defaults[$key] = $saved[$key];
                }
            }
        }

        $db    = $this->db();
        $query = $db->createQuery()
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($defaults, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('bettercategories'));
        $db->setQuery($query)->execute();
        $this->cleanCaches();

        return ['ok' => true, 'count' => count($defaults)];
    }

    /** A settings value: text (max. 30000 bytes) or a list of such values (max. 5 levels, 500 items). */
    private function cleanValue($value, int $depth)
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value) || is_string($value)) {
            $value = (string) $value;

            // long enough for a list of features with their words (a store-wide filter runs to several kB)
            return strlen($value) <= 30000 ? $value : null;
        }
        if (is_array($value) && $depth < 5 && count($value) <= 500) {
            $out = [];
            foreach ($value as $k => $v) {
                $v = $this->cleanValue($v, $depth + 1);
                if ($v !== null) {
                    $out[(string) $k] = $v;
                }
            }

            return $out;
        }

        return null;
    }

    /**
     * Makes the thumbnails of every category tile now (form values: width, quality, image sources), so
     * no visitor waits for them. Runs in steps of about 8 s; the page repeats the call until "done".
     */
    private function generateThumbnails(float $budget = 8.0, bool $clean = true): array
    {
        $p = $this->settings();
        if (!$p['thumbs']) {
            return ['error' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_THUMBS_OFF')];
        }
        if (!function_exists('imagewebp')) {
            return ['error' => Text::_('PLG_SYSTEM_BETTERCATEGORIES_ERROR_NO_WEBP')];
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(60);
        }

        $ids = array_filter(array_map('intval', explode(',', (string) $this->params->get('app_ids', ''))));
        if (!$ids) {
            $db    = $this->db();
            $query = $db->createQuery()
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__gridbox_app'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('products'));
            $ids = array_map('intval', $db->setQuery($query)->loadColumn() ?: []);
        }

        $this->thumbBudget = $budget;
        $this->thumbTime   = 0.0;
        $this->incomplete  = false;
        $manual = $this->manualImages();
        $images = [];
        foreach ($ids as $appId) {
            $categories = $this->loadCategories($appId);
            if ($p['popularImage']) {
                $this->addTopProductImages($appId, $categories);
            }
            foreach ($categories as $cat) {
                $image = $manual[$cat->id] ?? '';
                if ($image === '' && $p['gridboxImage']) {
                    $image = (string) $cat->image;
                }
                if ($image === '' && $p['popularImage']) {
                    $image = $cat->topImage;
                }
                if ($image !== '') {
                    $images[$image] = true;
                }
            }
        }

        $ready = $skipped = 0;
        foreach (array_keys($images) as $image) {
            [$src] = $this->thumbnail($image, $p);
            if ($this->incomplete) {
                return ['done' => false, 'total' => count($images), 'ready' => $ready, 'skipped' => $skipped];
            }
            $src !== '' ? $ready++ : $skipped++;
        }
        if ($clean) {
            $this->cleanCaches();
        }

        return ['done' => true, 'total' => count($images), 'ready' => $ready, 'skipped' => $skipped];
    }

    /** Deletes all thumbnails (they are made again on the next visits or with "generate"). */
    private function clearThumbnails(): array
    {
        $dir     = JPATH_ROOT . '/' . self::THUMB_DIR;
        $deleted = 0;
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $file) {
            if (preg_match('/^[0-9a-f]{16}-\d+\.webp(\.[0-9a-f]{8}\.tmp)?$/', $file) && @unlink($dir . '/' . $file)) {
                $deleted++;
            }
        }
        $this->cleanCaches();

        return ['ok' => true, 'deleted' => $deleted];
    }

    // ---------------------------------------------------------------- structured data

    /** schema.org ItemList of the listed categories (JSON-LD). */
    private function itemListSchema(string $name, array $items): string
    {
        if ($this->preview || !$items) {
            return '';
        }

        $list = [];
        foreach (array_values($items) as $i => $item) {
            $list[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $item['name'], 'url' => $this->absoluteUrl($item['url'])];
        }

        return $this->jsonLd(['@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => $name, 'numberOfItems' => count($list), 'itemListElement' => $list]);
    }

    /**
     * Name of a structured-data list: "<category>: subcategories" / "<category>: products" in the
     * site language (the store title on the store home), not the heading of the block.
     */
    private function listName(string $kind, int $appId, int $categoryId, string $title): string
    {
        $title = trim($title);
        if ($title === '') {
            $title = $this->appTitle($appId);
        }
        $this->loadLanguage();
        $key  = 'PLG_SYSTEM_BETTERCATEGORIES_SCHEMA_' . $kind . '_NAME';
        $name = Text::sprintf($key, $title);

        // language file missing (e.g. a site language without a translation): the title alone
        return str_contains($name, $key) ? $title : $name;
    }

    /**
     * schema.org ItemList of the products shown in the page's product list (setting, on by default):
     * their names and addresses (without the variant part, as their canonical address), in the order
     * a visitor sees them, numbered on from the earlier pages of the list. Taken from the finished
     * page, so it always matches the list (sorting, hidden products, store rules). Not on a filtered
     * list, the "show all" list or a page marked noindex (variants of the category page), not when
     * the list is hidden under the subcategories, and never twice.
     */
    private function productListSchema(string $body, $input, int $appId, int $categoryId): string
    {
        if ($this->preview || Page::hasFilters($input) || $input->getInt('bc-all', 0) === 1
            || str_contains($body, 'id="bettercategories-products-schema"')
            || str_contains($body, self::HIDE_LIST_CSS)) {
            return $body;
        }
        $bodyStart = stripos($body, '<body');
        if ($bodyStart === false || $this->noindex(substr($body, 0, $bodyStart))
            || !preg_match(GridboxList::LIST_TAG, $body, $m, PREG_OFFSET_CAPTURE, $bodyStart)) {
            return $body;
        }
        $start = $m[0][1];
        $end   = $this->findElementEnd($body, $start);
        if ($end === null) {
            return $body;
        }
        $element = substr($body, $start, $end - $start);
        if (!preg_match_all('#\sclass="(?:[^"]*\s)?(?:ba-blog-post-title|ba-content-title)(?:\s[^"]*)?"[^>]*>\s*<a\b[^>]*?\shref="([^"]*)"[^>]*>(.*?)</a>#is', $element, $links, PREG_SET_ORDER)) {
            return $body;
        }

        // The numbering of a next page goes on from the earlier ones, so it needs the real number of
        // products per page: only from the settings of this very element (its app layout or global
        // item). The fallbacks of elementConfig() (the last rendered element, the default layout with
        // the count of the cards shown) may belong to another list or be short on the last page: then
        // a next page gets no list rather than wrong positions.
        $offset = 0;
        $page   = max(1, $input->getInt('page', 1));
        if ($page > 1) {
            $limit = 0;
            if (GridboxList::available() && preg_match('/\sid="([A-Za-z0-9_-]+)"/', $m[0][0], $idm)) {
                [$item, $source] = GridboxList::elementConfig($appId, $idm[1], $element);
                $limit = \in_array($source, ['app', 'global item'], true) && \is_object($item) ? (int) ($item->limit ?? 0) : 0;
            }
            if ($limit <= 0) {
                return $body;
            }
            $offset = ($page - 1) * $limit;
        }

        $list = $seen = [];
        foreach ($links as [, $href, $name]) {
            $url = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            // the variant part of a product address goes (the product page gives the address without
            // it as canonical); an address without SEF (index.php?…&id=…) keeps its query, which names the product
            $url = preg_match('#(^|/)index\.php(\?|$)#i', $url) ? preg_replace('/#.*$/s', '', $url) : preg_replace('/[?#].*$/s', '', $url);
            $name = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            if ($url === '' || $name === '' || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            $list[]     = ['@type' => 'ListItem', 'position' => $offset + count($list) + 1, 'name' => $name, 'url' => $this->absoluteUrl($url)];
        }
        $close = strripos($body, '</body>');
        if (!$list || $close === false) {
            return $body;
        }

        $title = '';
        if ($categoryId > 0) {
            $db    = $this->db();
            $query = $db->createQuery()
                ->select($db->quoteName('title'))
                ->from($db->quoteName('#__gridbox_categories'))
                ->where($db->quoteName('id') . ' = ' . $categoryId);
            $title = (string) $db->setQuery($query)->loadResult();
        }
        $json = $this->jsonLd(['@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => $this->listName('PRODUCTS', $appId, $categoryId, $title), 'itemListElement' => $list]);
        $json = str_replace('<script type="application/ld+json">', '<script type="application/ld+json" id="bettercategories-products-schema">', $json);

        return substr($body, 0, $close) . $json . substr($body, $close);
    }

    /**
     * The page is marked noindex: a robots meta element of the head (attributes in any order and
     * quoting), or an X-Robots-Tag header set by Joomla or an extension before this point.
     */
    private function noindex(string $head): bool
    {
        if (preg_match_all('#<meta\b[^>]*>#i', $head, $metas)) {
            foreach ($metas[0] as $meta) {
                if (preg_match('#\bname\s*=\s*["\']?(?:robots|googlebot)["\'\s/>]#i', $meta)
                    && preg_match('#\bcontent\s*=\s*["\']?[^"\'>]*\b(?:noindex|none)\b#i', $meta)) {
                    return true;
                }
            }
        }
        foreach ($this->getApplication()->getHeaders() as $header) {
            if (strcasecmp((string) ($header['name'] ?? ''), 'X-Robots-Tag') === 0 && preg_match('/\b(?:noindex|none)\b/i', (string) ($header['value'] ?? ''))) {
                return true;
            }
        }
        foreach (headers_list() as $line) {
            if (stripos($line, 'X-Robots-Tag:') === 0 && preg_match('/\b(?:noindex|none)\b/i', $line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * schema.org BreadcrumbList: store → parent categories → current category. "Automatic" adds it
     * only when the page has no breadcrumb data of its own (e.g. from a breadcrumbs module).
     */
    private function breadcrumbSchema(int $appId, int $categoryId, array $categories, callable $rawLink, array $p): string
    {
        if ($this->preview || $this->moduleMode || $categoryId <= 0 || $p['schemaCrumbs'] === 'no' || ($p['schemaCrumbs'] === 'auto' && $this->pageCrumbs)) {
            return '';
        }

        $chain = [];
        $id    = $categoryId;
        while ($id > 0 && isset($categories[$id]) && count($chain) < 50) {
            array_unshift($chain, $categories[$id]);
            $id = $categories[$id]->parent;
        }

        $list = [['@type' => 'ListItem', 'position' => 1, 'name' => $this->appTitle($appId), 'item' => $this->absoluteUrl($rawLink(0))]];
        foreach ($chain as $cat) {
            $list[] = ['@type' => 'ListItem', 'position' => count($list) + 1, 'name' => $cat->title, 'item' => $this->absoluteUrl($rawLink($cat->id))];
        }

        return $this->jsonLd(['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $list]);
    }

    private function jsonLd(array $data): string
    {
        // JSON_HEX_TAG: a title can never close the script element
        return '<script type="application/ld+json">'
            . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE)
            . '</script>';
    }

    private function absoluteUrl(string $url): string
    {
        return preg_match('#^https?://#i', $url) ? $url : rtrim(Uri::getInstance()->toString(['scheme', 'host', 'port']), '/') . '/' . ltrim($url, '/');
    }

    /** Title of a store app (the first breadcrumb and the parent of top-level categories). */
    private function appTitle(int $appId): string
    {
        if (!isset($this->appTitles[$appId])) {
            $db    = $this->db();
            $query = $db->createQuery()
                ->select($db->quoteName('title'))
                ->from($db->quoteName('#__gridbox_app'))
                ->where($db->quoteName('id') . ' = ' . $appId);
            $this->appTitles[$appId] = trim((string) $db->setQuery($query)->loadResult()) ?: 'Store';
        }

        return $this->appTitles[$appId];
    }

    /**
     * "What is inside" panel of one category: optional title, links to its subcategories (up to the
     * limit, then "+N more"), and for the card back a link to the whole category. Interactive modes
     * get a toggle button (touch screens, keyboard); hover opens them too unless "click only" is set.
     */
    /** @return array{0: string, 1: string} toggle button, panel */
    private function subPanel(string $panelId, object $cat, array $kids, string $url, callable $link, array $p): array
    {
        $max   = $p['subMax'] > 0 ? $p['subMax'] : count($kids);
        $shown = array_slice($kids, 0, $max);
        $more  = count($kids) - count($shown);

        $list = '';
        foreach ($shown as $kid) {
            $list .= '<li><a href="' . $link($kid) . '">' . htmlspecialchars($kid->title, ENT_QUOTES, 'UTF-8') . '</a>'
                . ($p['subCounts'] ? ' <span class="bettercategories-count">(' . $kid->count . ')</span>' : '') . '</li>';
        }
        if ($more > 0) {
            $list .= '<li class="bettercategories-sub-more"><a href="' . $url . '">' . htmlspecialchars(sprintf($p['subMoreLabel'], $more), ENT_QUOTES, 'UTF-8') . '</a></li>';
        }

        $inner = ($p['subTitle'] !== '' ? '<div class="bettercategories-sub-title">' . htmlspecialchars($p['subTitle'], ENT_QUOTES, 'UTF-8') . '</div>' : '')
            . '<ul class="bettercategories-sublist bettercategories-sublist--' . $p['subStyle'] . '">' . $list . '</ul>'
            . ($this->subMarkup($p) === 'flip' ? '<a class="bettercategories-sub-all" href="' . $url . '">' . htmlspecialchars($p['subAllLabel'], ENT_QUOTES, 'UTF-8') . '</a>' : '');

        if ($this->subMarkup($p) === 'below') {
            return ['', '<div class="bettercategories-sub">' . $inner . '</div>'];
        }

        $label = htmlspecialchars(sprintf($p['subToggleLabel'], $cat->title), ENT_QUOTES, 'UTF-8');

        return [
            '<button type="button" class="bettercategories-toggle" aria-expanded="false" aria-controls="' . $panelId . '" aria-label="' . $label . '" title="' . $label . '">'
                . '<svg viewBox="0 0 12 12" width="12" height="12" aria-hidden="true" focusable="false"><path d="M6 1v10M1 6h10" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/></svg></button>',
            '<div class="bettercategories-sub" id="' . $panelId . '"><div class="bettercategories-sub-inner">' . $inner . '</div></div>',
        ];
    }

    /** CSS text-align of the alignment setting: left / right follow the writing direction (start / end), like the flex alignment does. */
    private function textAlign(array $p): string
    {
        return ['left' => 'start', 'center' => 'center', 'right' => 'end'][$p['align']] ?? 'start';
    }

    /** Validated settings (every value is safe to print into CSS/HTML). */
    private function settings(): array
    {
        $pick = function (string $key, array $allowed, string $default): string {
            $value = (string) $this->params->get($key, $default);

            return in_array($value, $allowed, true) ? $value : $default;
        };
        $int = fn (string $key, int $default, int $min, int $max) => max($min, min($max, (int) $this->params->get($key, $default)));

        $display = $pick('display', ['text', 'tiles'], 'text');
        $columns = $int('columns', 0, 0, 8);

        return [
            'heading'      => trim((string) $this->params->get('heading', 'Categories')),
            'headingTag'   => $pick('heading_tag', ['h2', 'h3', 'h4', 'div'], 'h2'),
            'counter'      => (bool) $this->params->get('show_counter', 1),
            'hideEmpty'    => (bool) $this->params->get('hide_empty', 1),
            'counterLeafOnly' => (bool) $this->params->get('counter_leaf_only', 0),
            'hideProducts' => (bool) $this->params->get('hide_products', 0),
            'hideFilters'  => (bool) $this->params->get('hide_filters', 0),
            'display'      => $display,
            'orientation'  => $this->direction($display),
            'align'        => $pick('align', ['left', 'center', 'right'], 'left'),
            // 0 = automatic: one column of text links, four tiles per row
            'colsDesktop'  => $columns ?: ($display === 'tiles' ? 4 : 1),
            'colsTablet'   => $int('columns_tablet', 0, 0, 8),
            'colsMobile'   => $int('columns_mobile', 0, 0, 8),
            'gap'          => $int('gap', 16, 0, 80),
            'fontSize'     => $this->cssSize((string) $this->params->get('font_size', '')),
            'headingSize'  => $this->cssSize((string) $this->params->get('heading_size', '')),
            'fontSizeMob'  => $this->cssSize((string) $this->params->get('font_size_mobile', '')),
            'headingSizeMob' => $this->cssSize((string) $this->params->get('heading_size_mobile', '')),
            'marginTop'    => $int('margin_top', 0, -200, 400),
            'marginBottom' => $int('margin_bottom', 24, -200, 400),
            'padSide'      => $int('padding_side', 0, 0, 200),
            'padSideMob'   => $int('padding_side_mobile', 16, 0, 200),
            'textColor'    => $this->cssColor((string) $this->params->get('text_color', '')),
            'linkColor'    => $this->cssColor((string) $this->params->get('link_color', '')),
            'hoverColor'   => $this->cssColor((string) $this->params->get('link_hover_color', '')),
            'style'        => $pick('tile_style', self::STYLES, 'below'),
            'shape'        => $pick('image_shape', self::SHAPES, 'rounded'),
            'ratio'        => self::RATIOS[$pick('image_ratio', array_keys(self::RATIOS), '1-1')],
            'fit'          => $pick('image_fit', ['contain', 'cover'], 'contain'),
            'radius'       => $int('image_radius', 12, 0, 60),
            'gridboxImage' => (bool) $this->params->get('use_gridbox_image', 1),
            'popularImage' => (bool) $this->params->get('use_popular_image', 1),
            'overlayColor' => $this->cssColor((string) $this->params->get('overlay_color', '')) ?: '#000000',
            'imageBg'      => $this->cssColor((string) $this->params->get('image_bg', '#ffffff')) ?: 'transparent',
            'tintColor'    => $this->cssColor((string) $this->params->get('tint_color', '')),
            'tintOpacity'  => $int('tint_opacity', 0, 0, 100) / 100,
            'hover'        => $pick('hover_effect', self::HOVERS, 'zoom'),
            'shadow'       => (bool) $this->params->get('shadow', 0),
            'shadowColor'  => $this->cssColor((string) $this->params->get('shadow_color', '#000000')) ?: '#000000',
            'shadowAngle'  => $int('shadow_angle', 90, 0, 360),
            'shadowDist'   => $int('shadow_distance', 8, 0, 100),
            'shadowBlur'   => $int('shadow_blur', 20, 0, 150),
            'shadowSpread' => $int('shadow_spread', 0, -50, 50),
            'shadowAlpha'  => $int('shadow_opacity', 20, 0, 100) / 100,
            'headTop'      => $int('heading_margin_top', 0, -100, 200),
            'headBottom'   => $int('heading_margin_bottom', 16, -100, 200),
            'capTop'       => $int('caption_margin_top', 10, -100, 200),
            'capBottom'    => $int('caption_margin_bottom', 0, -100, 200),
            'fill'         => $pick('fill_mode', ['left', 'center', 'stretch'], 'left'),
            // the panels of the subcategories: a mode for wider screens and one for phones (1.10.0: chosen by the
            // width of the screen in CSS and in the script, so the same HTML suits every device and page cache)
            'subMode'      => $this->subMode($display, 'desktop'),
            'subModeMobile' => $this->subMode($display, 'mobile'),
            'subTrigger'   => $pick('sub_trigger', ['hover', 'click'], 'hover'),
            'subStyle'     => $pick('sub_style', ['list', 'inline', 'chips'], 'list'),
            'subTitle'     => trim((string) $this->params->get('sub_title', 'In this category:')),
            'subMax'       => $int('sub_max', 6, 0, 50),
            'subCounts'    => (bool) $this->params->get('sub_counts', 0),
            'subBg'        => $this->cssColor((string) $this->params->get('sub_bg', '#ffffff')) ?: '#ffffff',
            'subColor'     => $this->cssColor((string) $this->params->get('sub_color', '')),
            'subAllLabel'  => trim((string) $this->params->get('sub_all_label', 'View all')) ?: 'View all',
            'subMoreLabel' => $this->printfLabel((string) $this->params->get('sub_more_label', '+%d more'), '+%d more'),
            'subToggleLabel' => $this->printfLabel((string) $this->params->get('sub_toggle_label', 'Subcategories of %s'), 'Subcategories of %s', 's'),
            'thumbs'       => (bool) $this->params->get('thumbnails', 1),
            'thumbWidth'   => $int('thumb_width', 480, 160, 1600),
            'thumbQuality' => $int('thumb_quality', 80, 40, 95),
            'leafSiblings' => (bool) $this->params->get('leaf_siblings', 0),
            'leafHeading'  => trim((string) $this->params->get('leaf_heading', 'Related categories')),
            'leafBack'     => (bool) $this->params->get('leaf_back', 1),
            'leafBackLabel' => $this->printfLabel((string) $this->params->get('leaf_back_label', 'Back to %s'), 'Back to %s', 's'),
            'schemaList'   => (bool) $this->params->get('schema_itemlist', 1),
            'schemaCrumbs' => $pick('schema_breadcrumb', ['auto', 'yes', 'no'], 'auto'),
            'eager'        => (bool) $this->params->get('first_row_eager', 1),
            'priceFrom'    => (bool) $this->params->get('price_from', 0),
            'priceLabel'   => $this->printfLabel((string) $this->params->get('price_from_label', 'from %s'), 'from %s', 's'),
            'priceColor'   => $this->cssColor((string) $this->params->get('price_color', '')),
            'iconText'     => (bool) $this->params->get('icon_text', 1),
            'iconTiles'    => $pick('icon_tiles', ['fallback', 'replace', 'name', 'off'], 'fallback'),
            'iconSize'     => $int('icon_size', 0, 0, 400),
            'iconColor'    => $this->cssColor((string) $this->params->get('icon_color', '')),
        ];
    }

    /**
     * List direction: rows (row by row), columns (column by column), scroll (one scrolling row) or
     * inline (text links in one wrapping line). Settings saved before 1.0.0 used vertical/horizontal.
     */
    private function direction(string $display): string
    {
        $value = (string) $this->params->get('orientation', 'rows');
        if ($value === 'vertical') {
            return 'rows';
        }
        if ($value === 'horizontal') {
            return $display === 'tiles' ? 'scroll' : 'inline';
        }
        if ($value === 'inline' && $display === 'tiles') {
            return 'rows';
        }

        return in_array($value, self::DIRECTIONS, true) ? $value : 'rows';
    }

    /**
     * Subcategory panel mode; card flip and side drawer need tiles (text links fall back to the drawer).
     * Phones can use their own mode: "auto" turns the flip and side panel (too small on a narrow tile)
     * into the drawer, "same" keeps the main mode.
     */
    private function subMode(string $display, string $device): string
    {
        $mode = (string) $this->params->get('sub_mode', 'none');
        $mode = in_array($mode, self::SUB_MODES, true) ? $mode : 'none';
        if ($device === 'mobile' && $mode !== 'none') {
            $phone = (string) $this->params->get('sub_mode_mobile', 'auto');
            if ($phone === 'auto') {
                $mode = in_array($mode, ['flip', 'side'], true) ? 'drawer' : $mode;
            } elseif ($phone !== 'same' && in_array($phone, self::SUB_MODES, true)) {
                $mode = $phone;
            }
        }

        return $display !== 'tiles' && in_array($mode, ['flip', 'side'], true) ? 'drawer' : $mode;
    }

    /** A label with exactly one printf placeholder of the given type (%d or %s), else the default. */
    private function printfLabel(string $value, string $default, string $type = 'd'): string
    {
        $value = trim(str_replace('%%', '', $value)) === '' ? '' : trim($value);

        return $value !== '' && substr_count($value, '%') === 1 && str_contains($value, '%' . $type) ? $value : $default;
    }

    private function cssSize(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^\d+(\.\d+)?$/', $value)) {
            return $value . 'px';
        }

        return preg_match('/^\d+(\.\d+)?(px|rem|em|%|vw)$/', $value) ? $value : '';
    }

    private function cssColor(string $value): string
    {
        $value = trim($value);

        return preg_match('/^(#[0-9a-fA-F]{3,8}|rgba?\([\d\s.,%]+\)|[a-zA-Z]{3,20})$/', $value) && strtolower($value) !== 'none' ? $value : '';
    }

    /**
     * Scoped styles of one block. Empty typography/colour settings leave the Gridbox theme values.
     */
    private function css(string $id, array $p): string
    {
        $s    = '#' . $id;
        $rows = [];

        $tablet = $p['colsTablet'] ?: $p['colsDesktop'];
        $mobile = $p['colsMobile'] ?: $tablet;
        // Per device: columns, font sizes and side margin (desktop and tablet share fonts and margin).
        $devices = [
            'desktop' => ['cols' => $p['colsDesktop'], 'font' => $p['fontSize'], 'head' => $p['headingSize'], 'pad' => $p['padSide']],
            'tablet'  => ['cols' => $tablet, 'font' => $p['fontSize'], 'head' => $p['headingSize'], 'pad' => $p['padSide']],
            'mobile'  => ['cols' => $mobile, 'font' => $p['fontSizeMob'] ?: $p['fontSize'], 'head' => $p['headingSizeMob'] ?: $p['headingSize'], 'pad' => $p['padSideMob']],
        ];
        $block = function (array $d) use ($s, $p): string {
            return "$s{--bcat-cols:{$d['cols']};padding-left:{$d['pad']}px;padding-right:{$d['pad']}px;" . ($d['font'] ? "font-size:{$d['font']};" : '') . '}'
                . ($d['head'] ? "$s .bettercategories-title{font-size:{$d['head']};}" : '')
                . $this->fillCss($s, $p, (int) $d['cols'])
                . $this->columnsCss($s, $p, (int) $d['cols']);
        };

        $rows[] = "$s{--bcat-gap:{$p['gap']}px;margin:{$p['marginTop']}px 0 {$p['marginBottom']}px;text-align:{$this->textAlign($p)};"
            . ($p['textColor'] ? "color:{$p['textColor']};" : '') . '}';
        $rows[] = $block($devices['desktop']);
        $rows[] = "$s .bettercategories-title{margin:{$p['headTop']}px 0 {$p['headBottom']}px;text-align:inherit;" . ($p['textColor'] ? 'color:inherit;' : '') . '}';
        $rows[] = "$s .bettercategories-list{list-style:none;margin:0;padding:0;gap:var(--bcat-gap);}";
        $rows[] = "$s,$s *,$s *::before,$s *::after{box-sizing:border-box;}";
        $rows[] = "$s .bettercategories-item{margin:0;padding:0;min-width:0;}";
        $rows[] = "$s .bettercategories-link{" . ($p['linkColor'] ? "color:{$p['linkColor']};" : '') . (($p['fontSize'] || $p['fontSizeMob']) ? 'font-size:inherit;' : '') . '}';
        if ($p['hoverColor']) {
            $rows[] = "$s .bettercategories-link:hover,$s .bettercategories-link:focus{color:{$p['hoverColor']};}";
        }
        $rows[] = "$s .bettercategories-count{opacity:.75;}";
        // icons: inline before the name (size of the text, or the chosen size), big in a tile's picture place
        $iconSize = $p['iconSize'] > 0 && $p['display'] !== 'tiles' ? $p['iconSize'] . 'px' : '1.15em';
        $rows[] = "$s .bc-icon{display:inline-block;flex:none;width:$iconSize;height:$iconSize;vertical-align:-.18em;margin-inline-end:.45em;object-fit:contain;"
            . ($p['iconColor'] ? "color:{$p['iconColor']};" : '') . '}';
        $rows[] = "$s i.bc-icon{width:auto;height:auto;font-size:$iconSize;line-height:1;}";
        // a link with an icon: the icon stays beside the name, a long name wraps beside it
        $rows[] = "$s .bettercategories-link:has(> .bc-icon){display:inline-flex;align-items:baseline;}";
        $rows[] = "$s .bettercategories-link > .bc-icon{align-self:flex-start;margin-top:.12em;vertical-align:0;}";
        if ($p['display'] === 'tiles') {
            $tileIcon = $p['iconSize'] > 0 ? $p['iconSize'] . 'px' : '42%';
            $rows[] = "$s .bettercategories-media--icon{display:flex;align-items:center;justify-content:center;container-type:inline-size;}";
            $rows[] = "$s .bettercategories-media--icon .bc-icon{width:$tileIcon;height:$tileIcon;margin:0;vertical-align:0;"
                . ($p['iconColor'] ? '' : 'color:' . ($p['linkColor'] ?: 'currentColor') . ';') . 'transition:transform .35s ease;}';
            $rows[] = "$s .bettercategories-media--icon i.bc-icon{width:auto;height:auto;font-size:" . ($p['iconSize'] > 0 ? $p['iconSize'] . 'px' : '42cqw') . ';}';
            $rows[] = "$s .bettercategories-link:hover .bettercategories-media--icon .bc-icon{transform:scale(1.06);}";
        }
        if ($p['priceFrom']) {
            $rows[] = "$s .bettercategories-price{font-size:.85em;font-weight:600;white-space:nowrap;" . ($p['priceColor'] ? "color:{$p['priceColor']};" : 'opacity:.85;')
                . ($p['display'] === 'tiles' ? 'display:block;margin-top:2px;' : 'margin-inline-start:.4em;') . '}';
        }

        $justify = ['left' => 'flex-start', 'center' => 'center', 'right' => 'flex-end'][$p['align']];

        $rowGap = $p['display'] === 'text' ? 'calc(var(--bcat-gap)/2)' : 'var(--bcat-gap)';
        switch ($p['orientation']) {
            case 'inline':
                // text links in one line, wrapping
                $rows[] = "$s .bettercategories-list{display:flex;flex-wrap:wrap;justify-content:$justify;column-gap:calc(var(--bcat-gap)*1.5);row-gap:$rowGap;}";
                break;
            case 'columns':
                // column by column: a grid, each item placed per device by columnsCss()
                $rows[] = "$s .bettercategories-list{display:grid;grid-template-columns:repeat(var(--bcat-cols),minmax(0,1fr));justify-content:$justify;row-gap:$rowGap;}";
                break;
            case 'scroll':
                // one row, scrolled sideways; --bcat-cols items fit the width
                $rows[] = "$s .bettercategories-list{display:grid;grid-auto-flow:column;grid-auto-columns:calc((100% - (var(--bcat-cols) - 1)*var(--bcat-gap))/var(--bcat-cols));overflow-x:auto;scroll-snap-type:x mandatory;padding-bottom:6px;row-gap:$rowGap;}";
                $rows[] = "$s .bettercategories-item{scroll-snap-align:start;}";
                break;
            default:
                // row by row: left to right, then the next row
                $rows[] = "$s .bettercategories-list{display:grid;grid-template-columns:repeat(var(--bcat-cols),minmax(0,1fr));justify-content:$justify;row-gap:$rowGap;}";
        }

        if ($p['display'] === 'tiles') {

            $radius = ['rect' => '0', 'rounded' => $p['radius'] . 'px', 'circle' => '50%'][$p['shape']];
            $ratio  = $p['shape'] === 'circle' ? '1 / 1' : $p['ratio'];

            $shadow = $p['shadow'] ? $this->shadow($p, 1.0) : '';
            $ease   = 'cubic-bezier(.2,.7,.2,1)';

            $rows[] = "$s .bettercategories-tile .bettercategories-link{display:flex;flex-direction:column;align-items:$justify;gap:0;height:100%;text-decoration:none;position:relative;transition:transform .35s $ease;}";
            $rows[] = "$s .bettercategories-media{display:block;width:100%;aspect-ratio:$ratio;border-radius:$radius;overflow:hidden;background:{$p['imageBg']};position:relative;isolation:isolate;transition:box-shadow .35s $ease,outline-color .35s;"
                . ($shadow ? "box-shadow:$shadow;" : '') . '}';
            $rows[] = "$s .bettercategories-media img{display:block;width:100%;height:100%;object-fit:{$p['fit']};position:relative;z-index:0;transition:transform .5s $ease,filter .5s;}";
            // colour tint over the image (::before), under the texts
            $rows[] = "$s .bettercategories-media::before{content:'';position:absolute;inset:0;z-index:1;pointer-events:none;background:" . ($p['tintColor'] ?: 'transparent')
                . ';opacity:' . ($p['hover'] === 'tint_show' ? 0 : $p['tintOpacity']) . ";transition:opacity .4s $ease;}";
            $rows[] = "$s .bettercategories-caption{display:block;width:100%;line-height:1.3;overflow-wrap:anywhere;hyphens:auto;position:relative;z-index:3;margin:{$p['capTop']}px 0 {$p['capBottom']}px;}";
            $rows[] = "$s .bettercategories-name{font-weight:600;}";

            $hover = "$s .bettercategories-tile .bettercategories-link:hover";
            switch ($p['hover']) {
                case 'zoom':
                    $rows[] = "$hover img{transform:scale(1.07);}";
                    break;
                case 'zoom_out':
                    $rows[] = "$s .bettercategories-media img{transform:scale(1.12);}";
                    $rows[] = "$hover img{transform:scale(1);}";
                    break;
                case 'lift':
                    $rows[] = "$hover{transform:translateY(-6px);}";
                    $rows[] = "$hover .bettercategories-media{box-shadow:" . ($p['shadow'] ? $this->shadow($p, 1.8) : '0 14px 28px rgba(0,0,0,.18)') . ';}';
                    break;
                case 'shine':
                    $rows[] = "$s .bettercategories-shine{position:absolute;top:0;left:-75%;z-index:2;width:50%;height:100%;pointer-events:none;"
                        . "background:linear-gradient(100deg,rgba(255,255,255,0) 0%,rgba(255,255,255,.55) 50%,rgba(255,255,255,0) 100%);transform:skewX(-20deg);}";
                    $rows[] = "$hover .bettercategories-shine{animation:bcat-shine-$id .8s ease-out;}";
                    $rows[] = "@keyframes bcat-shine-$id{to{left:125%;}}";
                    break;
                case 'grayscale':
                    $rows[] = "$s .bettercategories-media img{filter:grayscale(1);}";
                    $rows[] = "$hover img{filter:none;transform:scale(1.03);}";
                    break;
                case 'tint_reveal':
                    $rows[] = "$hover .bettercategories-media::before{opacity:0;}";
                    break;
                case 'tint_show':
                    $rows[] = "$hover .bettercategories-media::before{opacity:" . ($p['tintOpacity'] ?: .35) . ';' . ($p['tintColor'] ? '' : 'background:#000;') . '}';
                    break;
                case 'tilt':
                    $rows[] = "$hover img{transform:scale(1.08) rotate(-2deg);}";
                    break;
                case 'ring':
                    $rows[] = "$s .bettercategories-media{outline:3px solid transparent;outline-offset:3px;}";
                    $rows[] = "$hover .bettercategories-media{outline-color:" . ($p['hoverColor'] ?: ($p['linkColor'] ?: 'currentColor')) . ';}';
                    break;
            }
            if ($p['orientation'] === 'scroll' && $p['shadow']) {
                // room for the shadow inside the scrolling row
                $pad = $p['shadowDist'] + $p['shadowBlur'] + max(0, $p['shadowSpread']);
                $rows[] = "$s .bettercategories-list{padding:{$pad}px;margin:-{$pad}px;}";
            }

            switch ($p['style']) {
                case 'overlay':
                    // text over the bottom of the image on a gradient
                    $rows[] = "$s .bettercategories-caption{position:absolute;left:0;right:0;bottom:0;margin:0;max-height:100%;overflow:hidden;border-radius:0 0 $radius $radius;padding:" . ($p['shape'] === 'circle' ? '30% 18% 16%' : '32px 12px 10px') . ";color:#fff;font-size:.9em;"
                        . ($p['shape'] === 'circle' ? 'text-align:center;' : '')
                        . "background:linear-gradient(to top," . $this->alpha($p['overlayColor'], .75) . ',' . $this->alpha($p['overlayColor'], 0) . ');}';
                    $rows[] = "$s .bettercategories-caption .bettercategories-count{opacity:.9;}";
                    break;

                case 'cover':
                    // the image fills the tile, text centred over a tint
                    $rows[] = "$s .bettercategories-media img{object-fit:cover;}";
                    $rows[] = "$s .bettercategories-media::after{content:'';position:absolute;inset:0;z-index:1;background:" . $this->alpha($p['overlayColor'], .45) . ';transition:background .3s;}';
                    $rows[] = "$s .bettercategories-tile .bettercategories-link:hover .bettercategories-media::after{background:" . $this->alpha($p['overlayColor'], .3) . ';}';
                    $rows[] = "$s .bettercategories-caption{position:absolute;inset:0;margin:0;border-radius:$radius;display:flex;flex-direction:column;align-items:center;justify-content:center;overflow:hidden;padding:" . ($p['shape'] === 'circle' ? '16%' : '12px') . ";text-align:center;color:#fff;font-size:.95em;}";
                    break;

                case 'card':
                    // less side padding on a narrow tile (6 % of its width under 200 px): room for the name
                    $rows[] = "$s .bettercategories-tile .bettercategories-link{padding:12px min(12px,6%);border:1px solid rgba(0,0,0,.08);border-radius:" . ($p['shape'] === 'rect' ? '0' : $p['radius'] . 'px') . ';background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.06);transition:box-shadow .3s,transform .35s;}';
                    $rows[] = "$s .bettercategories-tile .bettercategories-link:hover{box-shadow:0 6px 18px rgba(0,0,0,.12);}";
                    break;
            }
            if ($p['style'] !== 'overlay' && $p['style'] !== 'cover') {
                $rows[] = "$s .bettercategories-caption{text-align:{$this->textAlign($p)};}";
            }
        }

        // Every width range explicitly (the base value above is the desktop's): the same HTML serves every
        // device, so a page kept by a page cache fits whoever sees it (1.10.0).
        $rows[] = '@media (min-width:1025px){ ' . $block($devices['desktop']) . ' }';
        $rows[] = '@media (min-width:769px) and (max-width:1024px){ ' . $block($devices['tablet']) . ' }';
        $rows[] = '@media (max-width:768px){ ' . $block($devices['mobile']) . ' }';

        if ($p['withSub']) {
            // one mode, or the mode of the wider screens and the one of phones, each at its widths
            $rows[] = $p['subMode'] === $p['subModeMobile']
                ? $this->subCss($s, $p, $p['subMode'])
                : '@media (min-width:769px){ ' . $this->subCss($s, $p, $p['subMode']) . ' }@media (max-width:768px){ ' . $this->subCss($s, $p, $p['subModeMobile']) . ' }';
        }

        if ($p['hideProducts'] && !$this->preview) {
            // Parent categories list subcategories only; products appear on the last level.
            $rows[] = self::HIDE_LIST_CSS;
            if ($p['hideFilters']) {
                $rows[] = '.ba-item-fields-filter{display:none!important}';
            }
        }

        return '<style>' . implode('', $rows) . '</style>';
    }

    /**
     * Fewer items than columns on this device: keep them left (default), centre them at the normal
     * column width, or stretch them over the full width.
     */
    private function fillCss(string $s, array $p, int $cols): string
    {
        $n = (int) ($p['items'] ?? 0);
        if ($p['fill'] === 'left' || $n <= 0 || $n >= $cols) {
            return '';
        }

        $width = "calc((100% - ($cols - 1)*var(--bcat-gap))/$cols)";
        switch ($p['orientation']) {
            case 'rows':
            case 'columns':
                return $p['fill'] === 'stretch'
                    ? "$s .bettercategories-list{grid-template-columns:repeat($n,minmax(0,1fr));}"
                    : "$s .bettercategories-list{grid-template-columns:repeat($n,$width);justify-content:center;}";
            case 'scroll':
                return $p['fill'] === 'stretch'
                    ? "$s .bettercategories-list{grid-auto-columns:calc((100% - ($n - 1)*var(--bcat-gap))/$n);}"
                    : "$s .bettercategories-list{justify-content:center;}";
            default: // inline text links
                return $p['fill'] === 'stretch'
                    ? "$s .bettercategories-item{flex:1 1 0;text-align:center;}"
                    : "$s .bettercategories-list{justify-content:center;}";
        }
    }

    /**
     * The "columns" layout on one device: each item's cell in the grid, column by column. The first columns
     * get one item more than the rest (7 items in 6 columns: 2-1-1-1-1-1), so no column stays empty.
     * Before 1.10.1 these were CSS columns: the browser balanced their heights, so tiles of different heights
     * (a name in two lines) ended 1-1-1-2-2 and equal ones 2-2-2-1 with the last columns empty.
     */
    private function columnsCss(string $s, array $p, int $cols): string
    {
        $n = (int) ($p['items'] ?? 0);
        if ($p['orientation'] !== 'columns' || $n <= 0) {
            return '';
        }
        if ($n < $cols && $p['fill'] !== 'left') {
            $cols = $n; // fillCss(): as many columns as items
        }
        $rows = (int) ceil($n / max(1, $cols));
        $long = $n - max(1, $cols) * ($rows - 1); // the columns with $rows items, the rest have one less
        $css  = '';
        for ($i = 0; $i < $n; $i++) {
            if ($i < $long * $rows) {
                [$col, $row] = [intdiv($i, $rows), $i % $rows];
            } else {
                $j = $i - $long * $rows;
                [$col, $row] = [$long + intdiv($j, $rows - 1), $j % ($rows - 1)];
            }
            $css .= "$s .bettercategories-item:nth-child(" . ($i + 1) . '){grid-area:' . ($row + 1) . '/' . ($col + 1) . ';}';
        }

        return $css;
    }

    /**
     * Styles of the subcategory panels ("what is inside") in one mode. The markup is the one of both modes
     * (subMarkup()): a mode without a button hides it, one that is not the card flip leaves the card as a
     * plain box and hides its "whole category" link.
     */
    private function subCss(string $s, array $p, string $mode): string
    {
        $markup = $this->subMarkup($p);
        if ($mode === 'none') {
            return "$s .bettercategories-toggle,$s .bettercategories-sub{display:none!important;}";
        }
        $bg     = $p['subBg'];
        $color  = $p['subColor'] ? "color:{$p['subColor']};" : '';
        $ease   = 'cubic-bezier(.2,.7,.2,1)';
        $radius = $p['display'] === 'tiles' ? ['rect' => '0', 'rounded' => $p['radius'] . 'px', 'circle' => '14px'][$p['shape']] : '8px';
        $open   = "$s .bettercategories-has-sub.is-open";
        // Hover opens panels only where a real pointer can hover (touch screens use the button).
        $hover  = $p['subTrigger'] === 'hover';
        // Keyboard focus on the category link opens the drawer and tooltip (flip and side would cover
        // the focused link); focus inside a panel keeps it open. Focus on the toggle button does not,
        // so Escape (which returns focus to the button) really closes the panel.
        $focus  = in_array($mode, ['drawer', 'tooltip'], true)
            ? "$s .bettercategories-has-sub:has(.bettercategories-link:focus-visible,.bettercategories-sub:focus-within)"
            : "$s .bettercategories-has-sub:has(.bettercategories-sub:focus-within)";
        $both   = fn (string $sel, string $decl) => "$open $sel,$focus $sel{{$decl}}"
            . ($hover ? "@media (hover:hover){ $s .bettercategories-has-sub:hover $sel{{$decl}} }" : '');

        $r = [];
        // Shared content
        $r[] = "$s .bettercategories-sub-title{font-weight:600;font-size:.85em;opacity:.8;margin:0 0 .35em;}";
        $r[] = "$s .bettercategories-sublist{list-style:none;margin:0;padding:0;font-size:.9em;line-height:1.45;}";
        $r[] = "$s .bettercategories-sublist li{margin:0;padding:0;}";
        $r[] = "$s .bettercategories-sublist a{text-decoration:none;" . ($p['linkColor'] ? "color:{$p['linkColor']};" : '') . '}';
        $r[] = "$s .bettercategories-sublist a:hover{text-decoration:underline;}";
        $r[] = "$s .bettercategories-sublist--inline li{display:inline;}";
        $r[] = "$s .bettercategories-sublist--inline li:not(:last-child)::after{content:', ';}";
        $r[] = "$s .bettercategories-sublist--chips{display:flex;flex-wrap:wrap;gap:6px;}";
        $r[] = "$s .bettercategories-sublist--chips a{display:inline-block;padding:3px 10px;border-radius:999px;background:rgba(0,0,0,.06);font-size:.9em;}";
        $r[] = "$s .bettercategories-sublist--chips a:hover{text-decoration:none;background:rgba(0,0,0,.12);}";
        $r[] = "$s .bettercategories-sub-more a{font-weight:600;}";
        $r[] = "$s .bettercategories-sub-all{display:inline-block;margin-top:.6em;font-weight:600;text-decoration:none;" . ($p['linkColor'] ? "color:{$p['linkColor']};" : '') . '}';
        $r[] = "$s .bettercategories-has-sub{position:relative;}";

        if ($markup === 'flip' && $mode !== 'flip') {
            // the card of the other mode: a plain box; its link to the whole category belongs to the flip
            $r[] = "$s .bettercategories-card{display:contents;}$s .bettercategories-sub-all{display:none;}";
        }
        if ($mode === 'below' || $mode === 'drawer') {
            // the list sits under the tile: the tile must not stretch over the list's space
            $r[] = "$s .bettercategories-has-sub > .bettercategories-link,$s .bettercategories-has-sub > .bettercategories-card > .bettercategories-link{height:auto;}";
        }
        if ($mode === 'below') {
            if ($markup !== 'below') {
                // the panels of the other mode: always shown, without their button
                $r[] = "$s .bettercategories-toggle{display:none;}";
            }
            $r[] = "$s .bettercategories-sub{margin-top:.4em;text-align:inherit;$color}";
            if ($p['display'] === 'tiles') {
                $r[] = "$s .bettercategories-tile .bettercategories-sub{text-align:{$this->textAlign($p)};}";
            }

            return implode('', $r);
        }

        // Toggle button: "+" that turns into "×"
        $r[] = "$s .bettercategories-toggle{position:absolute;top:8px;inset-inline-end:8px;z-index:6;width:30px;height:30px;padding:0;border:0;border-radius:50%;background:rgba(255,255,255,.92);box-shadow:0 1px 4px rgba(0,0,0,.2);cursor:pointer;display:flex;align-items:center;justify-content:center;color:#333;}";
        $r[] = "$s .bettercategories-toggle svg{display:block;width:12px;height:12px;transition:transform .3s $ease;}";
        $r[] = "$open .bettercategories-toggle svg{transform:rotate(45deg);}";
        $r[] = "$s .bettercategories-toggle:focus-visible{outline:2px solid currentColor;outline-offset:2px;}";
        if ($p['display'] !== 'tiles') {
            $r[] = "$s .bettercategories-toggle{position:relative;top:auto;inset-inline-end:auto;display:inline-flex;vertical-align:middle;width:22px;height:22px;margin-inline-start:6px;box-shadow:none;background:rgba(0,0,0,.06);}";
        }

        switch ($mode) {
            case 'drawer':
                // Slides open below the category and pushes the rest of the layout down.
                $r[] = "$s .bettercategories-list{align-items:start;}";
                $r[] = "$s .bettercategories-sub{display:grid;grid-template-rows:0fr;transition:grid-template-rows .35s $ease;}";
                $r[] = "$s .bettercategories-sub-inner{overflow:hidden;min-height:0;}";
                $r[] = "$s .bettercategories-sub-inner > *:first-child{margin-top:.6em;}";
                $r[] = "$s .bettercategories-sub-inner{padding:0 .75em;border-radius:$radius;background:$bg;$color}";
                $r[] = $both('.bettercategories-sub', 'grid-template-rows:1fr;');
                // a drawer widened across the row (narrow tiles) lies over the neighbouring tiles' free space
                $r[] = "$open,$focus" . "{z-index:7;}" . ($hover ? "@media (hover:hover){ $s .bettercategories-has-sub:hover{z-index:7;} }" : '');
                $r[] = $both('.bettercategories-sub-inner', 'padding-bottom:.6em;box-shadow:0 4px 14px rgba(0,0,0,.08);');
                // "columns" layout: the drawer lies over the tiles below (placed by site.js), the tile keeps its height
                $r[] = "$s.bettercategories--float .bettercategories-sub{position:fixed;top:0;left:0;}";
                $r[] = "$s.bettercategories--float::after{content:'';display:block;height:var(--bc-room,0px);}";
                break;

            case 'side':
                // Slides in from the side over the tile.
                $r[] = "$s .bettercategories-tile{overflow:hidden;border-radius:$radius;}";
                $r[] = "$s .bettercategories-sub{position:absolute;inset:0;z-index:5;overflow:hidden auto;overflow-wrap:break-word;scrollbar-width:thin;padding:14px;padding-inline-end:44px;background:$bg;$color"
                    . "transform:translateX(102%);transition:transform .4s $ease;text-align:start;}";
                // right-to-left: the panel comes from the other side
                $r[] = "[dir=rtl] $s .bettercategories-sub{transform:translateX(-102%);}";
                $r[] = $both('.bettercategories-sub', 'transform:translateX(0);box-shadow:-6px 0 18px rgba(0,0,0,.12);');
                break;

            case 'flip':
                // The tile turns over; its back lists the subcategories.
                $r[] = "$s .bettercategories-tile{perspective:1200px;}";
                $r[] = "$s .bettercategories-card{position:relative;height:100%;transform-style:preserve-3d;transition:transform .6s $ease;}";
                $r[] = "$s .bettercategories-card > .bettercategories-link{backface-visibility:hidden;-webkit-backface-visibility:hidden;}";
                $r[] = "$s .bettercategories-sub{position:absolute;inset:0;z-index:5;overflow:hidden auto;overflow-wrap:break-word;scrollbar-width:thin;padding:16px;padding-inline-end:44px;border-radius:$radius;background:$bg;$color"
                    . "transform:rotateY(180deg);backface-visibility:hidden;-webkit-backface-visibility:hidden;text-align:start;box-shadow:0 6px 18px rgba(0,0,0,.12);}";
                $r[] = $both('.bettercategories-card', 'transform:rotateY(180deg);');
                break;

            case 'tooltip':
                // A small bubble above the category.
                $r[] = "$s .bettercategories-sub{position:absolute;left:50%;bottom:calc(100% + 10px);z-index:30;width:max-content;max-width:min(300px,90vw);padding:12px 14px;border-radius:10px;background:$bg;$color"
                    . "box-shadow:0 10px 30px rgba(0,0,0,.18);text-align:start;opacity:0;visibility:hidden;pointer-events:none;transform:translate(calc(-50% + var(--bc-dx,0px)),6px);transition:opacity .2s,transform .2s $ease,visibility 0s linear .2s;}";
                $r[] = "$s .bettercategories-sub::after{content:'';position:absolute;left:50%;top:100%;margin-left:calc(-7px - var(--bc-dx,0px));border:7px solid transparent;border-top-color:$bg;}";
                // an invisible bridge so the pointer can move from the category to the bubble
                $r[] = "$s .bettercategories-sub::before{content:'';position:absolute;left:0;right:0;top:100%;height:12px;}";
                // no room above (top of the window): the bubble opens below the category
                $r[] = "$s .bettercategories-sub.bettercategories-sub--down{bottom:auto;top:calc(100% + 10px);}";
                $r[] = "$s .bettercategories-sub--down::after{top:auto;bottom:100%;border-top-color:transparent;border-bottom-color:$bg;}";
                $r[] = "$s .bettercategories-sub--down::before{top:auto;bottom:100%;}";
                $r[] = $both('.bettercategories-sub', 'opacity:1;visibility:visible;pointer-events:auto;transform:translate(calc(-50% + var(--bc-dx,0px)),0);transition-delay:0s;');
                break;
        }

        return implode('', $r);
    }

    /**
     * box-shadow from the angle (direction the shadow falls: 0° = right, 90° = down), distance, blur,
     * spread, colour and opacity settings; $scale enlarges it (hover "lift").
     */
    private function shadow(array $p, float $scale): string
    {
        $rad = deg2rad($p['shadowAngle']);
        $x   = round(cos($rad) * $p['shadowDist'] * $scale, 1);
        $y   = round(sin($rad) * $p['shadowDist'] * $scale, 1);
        $blur = round($p['shadowBlur'] * $scale, 1);

        return "{$x}px {$y}px {$blur}px {$p['shadowSpread']}px " . $this->alpha($p['shadowColor'], min(1, $p['shadowAlpha'] * ($scale > 1 ? 1.25 : 1)));
    }

    /** Colour with opacity, from a #rgb/#rrggbb value (other formats are returned unchanged). */
    private function alpha(string $color, float $opacity): string
    {
        if (!preg_match('/^#([0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $color, $m)) {
            return $color;
        }

        $hex = strlen($m[1]) <= 4 ? preg_replace('/(.)/', '$1$1', substr($m[1], 0, 3)) : substr($m[1], 0, 6);
        [$r, $g, $b] = array_map('hexdec', str_split($hex, 2));

        return "rgba($r,$g,$b,$opacity)";
    }
}
