#!/usr/bin/env python3
"""Prices "from" of Better Categories tiles against Gridbox's own prices, on a test site with Gridbox 2 or 3.

    python3 -I tools/gridbox_check.py gbx-web 18091        # Gridbox 3
    python3 -I tools/gridbox_check.py gbx-zn-test 18098    # Gridbox 2

A last-level category whose products all have a plain price (no sale price, no variations) is taken; its
tile on the parent page shows the lowest price. With two overlapping store sales for every product
(10 % with the lower id, 30 % with the higher) the tile must follow the rule of the Gridbox installed
(2: the first sale counts, 3: the last) and Gridbox's own live search must show that rule for one of
the products. In a second currency picked by the visitor (Gridbox 3: its table of currencies,
Gridbox 2: the store settings) the tile shows that currency. The plugin settings "price from" and
"cache 0 min" are set for the check; every row added or changed is put back at the end. Exit 1 when a
check fails. (After Better Search's tools/gridbox_check.py, 2.0.0.)
"""
import json
import re
import subprocess
import sys
import urllib.parse
import urllib.request

C, PORT = sys.argv[1], sys.argv[2]
BASE = f'http://localhost:{PORT}/index.php'

# SQL in the container with the site's own credentials (never printed); rows as JSON
PHP = r'''
require "/var/www/html/configuration.php"; $c = new JConfig;
$m = new mysqli($c->host, $c->user, $c->password, $c->db);
$m->query("SET SESSION sql_mode = ''"); // as Joomla: Gridbox writes zero dates
$out = [];
foreach (json_decode(stream_get_contents(STDIN)) as $sql) {
    $r = $m->query(str_replace("#__", $c->dbprefix, $sql));
    $out[] = $r === true ? $m->insert_id : $r->fetch_all(MYSQLI_ASSOC);
}
echo json_encode($out);
'''


def sql(*queries):
    res = subprocess.run(['docker', 'exec', '-i', C, 'php', '-r', PHP], input=json.dumps(queries),
                         capture_output=True, text=True)
    if res.returncode:
        sys.exit('SQL failed: ' + res.stdout[-300:] + res.stderr[-300:])
    return json.loads(res.stdout)


def q(s):
    return "'" + s.replace('\\', '\\\\').replace("'", "\\'") + "'"


def get(params, currency=''):
    req = urllib.request.Request(BASE + '?' + urllib.parse.urlencode(params))
    if currency:
        req.add_header('Cookie', 'gridbox-currency=' + currency)
    with urllib.request.urlopen(req, timeout=60) as r:
        return r.read().decode('utf-8')


def price(token):
    """One price as shown: digits with spaces, dots or commas; the last dot or comma followed by one
    or two digits is the decimal point, every other one separates thousands."""
    token = token.replace(' ', '')
    m = re.fullmatch(r'(.*?)[.,](\d{1,2})', token)
    whole, cents = (m.group(1), m.group(2)) if m else (token, '0')
    return round(float(re.sub(r'[.,]', '', whole) + '.' + cents), 2)


def numbers(html):
    text = re.sub(r'<[^>]+>', ' ', html).replace(' ', ' ')
    return sorted(price(n) for n in re.findall(r'\d(?:[\d .,]*\d)?', text))


# shortcut: a price with 3 or 4 decimals reads as thousands ("1,234" = 1234); upgrade if a test shop shows them
assert numbers('123.45') == [123.45] and numbers('1234,56') == [1234.56] and numbers('od 3 500,00 zł netto') == [3500.0]
assert numbers('1.234,56') == [1234.56] and numbers('XB 297,50') == [297.5]


def gridbox_prices(title, currency=''):
    html = get({'option': 'com_gridbox', 'task': 'store.getLiveSearchData', 'type': 'store-search', 'search': title}, currency)
    for row in re.split(r'(?=<a [^>]*class="ba-live-search-item-row|<div class="ba-live-search-product-row)', html):
        if f'aria-label="{title}"' in row:
            cell = re.search(r'class="ba-live-search-(?:item-price|product-price-cell)"(.*?)(?:ba-live-search-add-to-cart|</a>|$)', row, re.S)
            return numbers(cell.group(1)) if cell else []
    return None


def tile(app, parent, name, currency=''):
    """The text of the price on the tile named so, on the parent category page; None without such a tile."""
    html = get({'option': 'com_gridbox', 'view': 'blog', 'app': app, 'id': parent}, currency)
    m = re.search(r'class="bettercategories-name">' + re.escape(name) + r'</span>.*?(?:class="bettercategories-price">([^<]*)<|</a>)', html, re.S)
    return None if not m else (m.group(1) or '')


failures = []


def check(name, ok, detail=''):
    print(('ok   ' if ok else 'FAIL ') + name + (f'  ({detail})' if detail else ''))
    if not ok:
        failures.append(name)


version = sql("SELECT JSON_UNQUOTE(JSON_EXTRACT(manifest_cache, '$.version')) v FROM #__extensions WHERE element = 'com_gridbox' AND type = 'component'")[0][0]['v']
gb3 = int(version.split('.')[0]) >= 3
print(f'{C}: Gridbox {version}')

# last-level categories with a parent, whose published products all have a plain price, none mapped from elsewhere
simple = "d.price + 0 > 0 AND d.sale_price = '' AND d.variations IN ('', '{}', '[]')"
cands = sql("SELECT c.id, c.app_id, c.parent, c.title FROM #__gridbox_categories c JOIN #__gridbox_app a ON a.id = c.app_id AND a.type = 'products'"
            " WHERE c.published = 1 AND c.parent > 0 AND NOT EXISTS (SELECT 1 FROM #__gridbox_categories s WHERE s.parent = c.id)"
            " AND NOT EXISTS (SELECT 1 FROM #__gridbox_category_page_map pm WHERE pm.category_id = c.id)"
            " AND EXISTS (SELECT 1 FROM #__gridbox_pages p WHERE p.page_category = c.id AND p.published = 1)"
            " AND NOT EXISTS (SELECT 1 FROM #__gridbox_pages p LEFT JOIN #__gridbox_store_product_data d ON d.product_id = p.id"
            f"   WHERE p.page_category = c.id AND p.published = 1 AND NOT ({simple}))"
            " ORDER BY c.id LIMIT 40")[0]
undo = []


def restore(n=None):
    """Puts back the last n changes (all by default), each on its own: one that fails does not stop the others."""
    while undo and (n is None or n > 0):
        try:
            sql(undo[-1])
        except SystemExit as e:
            print(f'NOT RESTORED: {undo[-1]}  ({e})')
            failures.append('restore')
        undo.pop()
        n = None if n is None else n - 1


try:
    params = sql("SELECT params FROM #__extensions WHERE element = 'bettercategories' AND folder = 'system'")[0][0]['params']
    undo.append(f"UPDATE #__extensions SET params = {q(params)} WHERE element = 'bettercategories' AND folder = 'system'")
    p = json.loads(params)
    p.update({'price_from': '1', 'cache_time': '0'})
    sql(f"UPDATE #__extensions SET params = {q(json.dumps(p, ensure_ascii=False))} WHERE element = 'bettercategories' AND folder = 'system'")

    # the shop's own sales are switched off for the check
    own = [r['id'] for r in sql("SELECT id FROM #__gridbox_store_sales WHERE published = 1")[0]]
    if own:
        undo.append(f"UPDATE #__gridbox_store_sales SET published = 1 WHERE id IN ({','.join(own)})")
        sql(f"UPDATE #__gridbox_store_sales SET published = 0 WHERE id IN ({','.join(own)})")

    cat = None
    for c in cands:
        text = tile(c['app_id'], c['parent'], c['title'])
        if text and numbers(text):
            cat = c
            break
    if not cat:
        sys.exit('no last-level category with plain prices whose tile shows a price')
    app, parent, name = cat['app_id'], cat['parent'], cat['title']
    base = numbers(tile(app, parent, name))[0]
    # one of its products, found by Gridbox's own live search: its price shows Gridbox's rule
    prods = sql(f"SELECT p.id, p.title, d.price FROM #__gridbox_pages p JOIN #__gridbox_store_product_data d ON d.product_id = p.id"
                f" WHERE p.page_category = {int(cat['id'])} AND p.published = 1 AND (SELECT COUNT(*) FROM #__gridbox_pages t WHERE t.title = p.title) = 1"
                " ORDER BY d.price + 0 LIMIT 10")[0]
    prod = next((r for r in prods if '"' not in r['title'] and gridbox_prices(r['title'])), None)
    print(f'category {cat["id"]} "{name}" (tile on {parent}): from {base}' + (f'; product {prod["id"]} "{prod["title"]}"' if prod else ''))

    # two sales for every product: 10 % (lower id) and 30 % (higher id)
    cols = ', order_list' if gb3 else ''
    vals = ', 0' if gb3 else ''
    for d in (10, 30):
        sid = sql(f"INSERT INTO #__gridbox_store_sales (title, published, applies_to, discount, unit, access, publish_up, publish_down{cols})"
                  f" VALUES ('bc-check {d}', 1, '*', '{d}', '%', 1, '0000-00-00 00:00:00', '0000-00-00 00:00:00'{vals})")[0]
        undo.append(f"DELETE FROM #__gridbox_store_sales WHERE id = {sid}")
    factor = 0.7 if gb3 else 0.9
    if prod:
        gb = gridbox_prices(prod['title'])
        check(f'Gridbox applies the {"last" if gb3 else "first"} sale', bool(gb) and abs(min(gb) - float(prod['price']) * factor) < 1, f'gridbox {gb}, price {prod["price"]}')
    shown = numbers(tile(app, parent, name) or '')
    check('tile "from" price with overlapping sales', bool(shown) and abs(shown[0] - base * factor) < 0.02, f'{shown} vs {round(base * factor, 2)}')
    restore(2)

    # a second currency, picked in the switcher: 1 PLN = 0.25 XBS
    if gb3:
        cid = sql("INSERT INTO #__gridbox_store_currencies (published, title, symbol, code, position, thousand, `separator`, decimals, `default`, rate, language, order_list)"
                  " VALUES (1, 'bc-check', 'XB', 'XBS', 'left-currency-position', ' ', ',', 2, 0, '0.25', '*', 99)")[0]
        undo.append(f"DELETE FROM #__gridbox_store_currencies WHERE id = {cid}")
    else:
        store = sql("SELECT `key` FROM #__gridbox_api WHERE service = 'store'")[0][0]['key']
        data = json.loads(store)
        data['currencies']['list'].append({'symbol': 'XB', 'code': 'XBS', 'position': 'left-currency-position', 'thousand': ' ',
                                           'separator': ',', 'decimals': '2', 'default': False, 'rate': 0.25, 'title': 'bc-check', 'language': '*'})
        undo.append(f"UPDATE #__gridbox_api SET `key` = {q(store)} WHERE service = 'store'")
        sql(f"UPDATE #__gridbox_api SET `key` = {q(json.dumps(data, ensure_ascii=False))} WHERE service = 'store'")
    if prod:
        gb = gridbox_prices(prod['title'], 'XBS')
        check('Gridbox shows the second currency', gb == [round(float(prod['price']) * 0.25, 2)], f'gridbox {gb}')
    text = tile(app, parent, name, 'XBS') or ''
    check('tile in the second currency', 'XB' in text and numbers(text)[:1] == [round(base * 0.25, 2)], text.strip())
finally:
    restore()

print('all checks passed' if not failures else f'{len(failures)} failed')
sys.exit(1 if failures else 0)
