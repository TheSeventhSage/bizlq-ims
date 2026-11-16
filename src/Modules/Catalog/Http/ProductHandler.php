<?php
declare(strict_types=1);

namespace Ims\Modules\Catalog\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\{Pages, Urls};
use Ims\Modules\Catalog\CatalogService;

// Products: list with filters, add, edit, remove, CSV export.
final class ProductHandler
{
    public function __construct(private CatalogService $catalog = new CatalogService()) {}

    public function index(Request $req, Context $ctx): Response
    {
        $f = ['search' => $req->str('search'), 'category_id' => $req->int('category_id'), 'sort' => $req->str('sort', 'name'), 'dir' => $req->str('dir', 'asc')];
        $list = $this->catalog->products($ctx, $f, max(1, $req->int('page', 1)));
        $html = Pages::view('Catalog')->render('products', [
            'rows' => $list['data'], 'pg' => $list['pagination'], 'f' => $f, 'categories' => $this->catalog->categoryOptions($ctx),
            'money' => $ctx->can('financials.view'), 'canManage' => $ctx->can('products.manage'), 'csrf' => \CSRF::token(), 'url' => Urls::to('/products'),
        ]);
        return Pages::shell('Products', $html, 'products');
    }

    public function create(Request $req, Context $ctx): Response { return $this->form($ctx, null, [], []); }

    public function edit(Request $req, Context $ctx): Response
    {
        $p = $this->catalog->product($ctx, (int)$req->param('id'));
        if (!$p) return Response::status(404, 'That product does not exist.');
        return $this->form($ctx, $p, [], []);
    }

    public function store(Request $req, Context $ctx): Response { return $this->save($req, $ctx, null); }

    public function update(Request $req, Context $ctx): Response { return $this->save($req, $ctx, (int)$req->param('id')); }

    public function delete(Request $req, Context $ctx): Response
    {
        [$ok, $why] = $this->catalog->deleteProduct($ctx, (int)$req->param('id'), $req->ip);
        return Response::redirect(Urls::to('/products'), 303)->withFlash($ok ? 'success' : 'error', $ok ? 'Product removed.' : $why);
    }

    public function export(Request $req, Context $ctx): Response
    {
        $money = $ctx->can('financials.view');
        $rows = $this->catalog->exportRows($ctx, ['search' => $req->str('search'), 'category_id' => $req->int('category_id')]);
        $head = ['Product', 'Category', 'Unit', 'Selling price', 'Stock', 'Reorder level'];
        if ($money) array_push($head, 'Cost price', 'Margin %', 'Stock value');
        $out = (function () use ($rows, $money) {
            foreach ($rows as $r) {
                $line = [$r['name'], $r['category_name'], $r['unit'], number_format($r['selling_price'] / 100, 2, '.', ''), (float)$r['quantity'], (int)$r['reorder_level']];
                if ($money) array_push($line, number_format($r['cost_price'] / 100, 2, '.', ''), $r['margin_pct'] ?? '', number_format($r['stock_value'] / 100, 2, '.', ''));
                yield $line;
            }
        })();
        return Response::csv('products-' . $ctx->today() . '.csv', $head, $out);
    }

    private function save(Request $req, Context $ctx, ?int $id): Response
    {
        $in = $req->post;
        [$ok, $res] = $this->catalog->saveProduct($ctx, $id, $in, $req->files['image'] ?? null, $req->ip);
        if (!$ok) {
            $p = $id !== null ? $this->catalog->product($ctx, $id) : null;
            return $this->form($ctx, $p, is_array($res) ? $res : ['name' => $res], $in);
        }
        return Response::redirect(Urls::to('/products'), 303)->withFlash('success', $id === null ? 'Product added.' : 'Product updated.');
    }

    private function form(Context $ctx, ?array $p, array $errors, array $old): Response
    {
        $html = Pages::view('Catalog')->render('product_form', [
            'p' => $p, 'errors' => $errors, 'old' => $old, 'categories' => $this->catalog->categoryOptions($ctx), 'taxes' => $this->catalog->taxOptions($ctx, isset($p['tax_class_id']) ? (int)$p['tax_class_id'] : null),
            'money' => $ctx->can('financials.view'), 'canPrice' => $ctx->can('prices.manage') || $p === null, 'csrf' => \CSRF::token(), 'url' => Urls::to('/products'),
            'canCategory' => $ctx->can('products.manage'), 'categoryUrl' => Urls::to('/categories'),
        ]);
        return Pages::shell($p ? 'Edit product' : 'Add product', $html, 'products', $errors ? 422 : 200);
    }
}
