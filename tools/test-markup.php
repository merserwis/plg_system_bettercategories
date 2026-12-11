<?php
/**
 * How Better Categories finds its places in a Gridbox page, on samples of Gridbox 2 and Gridbox 3 markup (2.0.0):
 * the product list element, the description block of the category header, the parts
 * of the list a filter replaces and the sorting menu. Run in a container with Joomla (its vendor autoload):
 *
 *   docker cp plg_system_bettercategories/src gbx-web:/tmp/bc-src && docker cp tools/test-markup.php gbx-web:/tmp/ \
 *     && docker exec gbx-web php /tmp/test-markup.php /tmp/bc-src
 *
 * Exit code 0 = every check passed.
 */

define('_JEXEC', 1);
require '/var/www/html/libraries/vendor/autoload.php';
$src = rtrim($argv[1] ?? '/var/www/html/plugins/system/bettercategories/src', '/');
spl_autoload_register(function (string $class) use ($src): void {
    $prefix = 'Merserwis\\Plugin\\System\\BetterCategories\\';
    if (str_starts_with($class, $prefix)) {
        $file = $src . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use Joomla\Registry\Registry;
use Merserwis\Plugin\System\BetterCategories\Description\Description;
use Merserwis\Plugin\System\BetterCategories\Filter\GridboxList;
use Merserwis\Plugin\System\BetterCategories\Filter\Page;

$failed = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($detail !== '' ? "  ($detail)" : '') . "\n";
    $failed += $ok ? 0 : 1;
}
/** A private method of an object made without its constructor (only what the method itself needs is set). */
function call(object $object, string $method, ...$args)
{
    return (new ReflectionMethod($object, $method))->invoke($object, ...$args);
}

// ---------------------------------------------------------------- the product list element
$v2list = '<div class="ba-item-blog-posts ba-item" id="item-1"><div class="ba-blog-posts-wrapper ba-grid-layout"></div></div>';
$v3list = '<div class="ba-item ba-item-category-list" id="item-1"><div class="ba-layout-grid ba-content-list"></div></div>';
check('list element: Gridbox 2 class', preg_match(GridboxList::LIST_TAG, $v2list, $m) === 1 && str_contains($m[0], 'id="item-1"'));
check('list element: Gridbox 3 class (after "ba-item")', preg_match(GridboxList::LIST_TAG, $v3list, $m) === 1 && str_contains($m[0], 'id="item-1"'));
check('list element: not a longer class name', preg_match(GridboxList::LIST_TAG, '<div class="ba-item-category-list-x"><div class="x-ba-item-blog-posts">') === 0);
check('list element: not the recent posts of Gridbox 3', preg_match(GridboxList::LIST_TAG, '<div class="ba-item ba-item-recent-posts">') === 0);
// (which way the list is rendered, GridboxList::available(), needs a running Joomla: checked by tools/test-front.mjs)

// ---------------------------------------------------------------- the description block of the category header
$params = new Registry(['desc_position' => 'after_products']);
$desc   = (new ReflectionClass(Description::class))->newInstanceWithoutConstructor();
(function () use ($params) { $this->params = $params; })->call($desc);

$v2page = '<html><head></head><body><div class="ba-item-category-intro ba-item" id="item-2"><div class="intro-post-wrapper">'
    . '<div class="intro-post-title-wrapper"><h1>Cat</h1></div><div class="intro-post-info"><div class="intro-category-description">Category Description</div></div>'
    . '</div></div>' . $v2list . '</body></html>';
[$out] = $desc->prepare($v2page, 1, 2, false);
check('Gridbox 2: description block and its empty wrapper taken off', !str_contains($out, 'intro-category-description') && !str_contains($out, 'intro-post-info') && str_contains($out, '<h1>Cat</h1>'));

$card   = '<div class="ba-content-wrapper"><div class="ba-content-caption"><div class="ba-content-description">Card text</div></div></div>';
$v3page = '<html><head></head><body><div class="ba-item ba-item-category-list" id="item-1"><div class="ba-layout-grid ba-content-list">' . $card . '</div></div>'
    . '<div class="ba-item-category-intro ba-item" id="item-2"><div class="ba-content-wrapper ba-content-sortable"><div class="ba-content-caption">'
    . '<div class="ba-content-title-wrapper" style="order: 2;"><h1 class="ba-content-title">Cat</h1></div>'
    . '<div class="ba-content-info" style="order: 3;"> <div class="ba-content-description"><p>Old text</p><script>var s = "</div>";</script></div> </div>'
    . '</div></div></div>' . $card . '</body></html>';
[$out] = $desc->prepare($v3page, 1, 2, false);
check('Gridbox 3: the header\'s description block and its empty wrapper taken off', !str_contains($out, 'Old text') && !str_contains($out, 'ba-content-info') && str_contains($out, '<h1 class="ba-content-title">Cat</h1>'));
check('Gridbox 3: descriptions of product cards (before and after the header) stay', substr_count($out, 'Card text') === 2);

$params->set('desc_position', 'layout');
[$out] = $desc->prepare($v3page, 1, 2, false);
check('Gridbox 3, in the layout block: only the header\'s block emptied', !str_contains($out, 'Old text') && str_contains($out, '<div class="ba-content-info" style="order: 3;"> <div class="ba-content-description"></div>') && substr_count($out, 'Card text') === 2);
[$out] = $desc->prepare(str_replace('ba-item-category-intro', 'ba-item-other', $v3page), 1, 2, false);
check('Gridbox 3, no category header: nothing taken as the block', str_contains($out, 'Old text') && substr_count($out, 'Card text') === 2);

// ---------------------------------------------------------------- the parts of the list a filter replaces
$page = (new ReflectionClass(Page::class))->newInstanceWithoutConstructor();
$v2el = '<div class="ba-item-blog-posts ba-item" id="item-1"><div class="ba-blog-posts-header"><div class="blog-posts-sorting-wrapper">'
    . '<select class="blog-posts-sorting" data-url="/shop/cat?sort-by="></select></div></div><div class="ba-blog-posts-wrapper ba-grid-layout"><div class="ba-blog-post">A</div></div>'
    . '<div class="ba-blog-posts-pagination-wrapper"><div class="ba-blog-posts-pagination">P</div></div></div>';
$v3el = '<div class="ba-item ba-item-category-list" id="item-1"><div class="ba-content-controls"><select class="ba-content-sorting" data-url="/shop/cat?sort-by="></select></div>'
    . '<div class="ba-layout-grid ba-content-list"><div class="ba-content-wrapper">A</div></div><div class="ba-content-pagination"><a href="?page=2">2</a></div></div>';
foreach (['Gridbox 2' => $v2el, 'Gridbox 3' => $v3el] as $gb => $el) {
    $out = call($page, 'replaceInner', $el, 'ba-blog-posts-wrapper|ba-content-list', '<i>NEW</i>');
    $out = call($page, 'replaceInner', $out, 'ba-blog-posts-pagination-wrapper|ba-content-pagination', '');
    check("$gb: cards replaced", str_contains($out, '<i>NEW</i></div>') && !str_contains($out, '>A<'));
    check("$gb: pagination emptied", !str_contains($out, '>P<') && !str_contains($out, 'page=2'));
    $out = call($page, 'sortingUrl', $el, 'f-brand=a%2Cb');
    check("$gb: sorting menu keeps the filters", str_contains($out, 'data-url="/shop/cat?f-brand=a%2Cb&amp;sort-by="'));
}
check('replaceInner: a class name with regex characters is taken literally', call($page, 'replaceInner', '<div class="a.b">x</div><div class="axb">y</div>', 'a.b', 'Z') === '<div class="a.b">Z</div><div class="axb">y</div>');

echo $failed ? "$failed failed\n" : "all passed\n";
exit($failed ? 1 : 0);
