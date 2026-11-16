<?php
declare(strict_types=1);

namespace Ims\Modules\Catalog\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\{Pages, Urls};
use Ims\Modules\Catalog\CatalogService;

// Categories: list with product counts, add, rename, delete when empty.
final class CategoryHandler
{
    public function __construct(private CatalogService $catalog = new CatalogService()) {}

    public function index(Request $req, Context $ctx, ?string $error = null, array $old = []): Response
    {
        $html = Pages::view('Catalog')->render('categories', [
            'rows' => $this->catalog->categories($ctx), 'error' => $error, 'old' => $old, 'canManage' => $ctx->can('products.manage'),
            'csrf' => \CSRF::token(), 'url' => Urls::to('/categories'),
        ]);
        return Pages::shell('Categories', $html, 'categories', $error ? 422 : 200);
    }

    public function store(Request $req, Context $ctx): Response { return $this->save($req, $ctx, null); }

    public function update(Request $req, Context $ctx): Response { return $this->save($req, $ctx, (int)$req->param('id')); }

    public function delete(Request $req, Context $ctx): Response
    {
        [$ok, $why] = $this->catalog->deleteCategory($ctx, (int)$req->param('id'), $req->ip);
        return Response::redirect(Urls::to('/categories'), 303)->withFlash($ok ? 'success' : 'error', $ok ? 'Category deleted.' : $why);
    }

    private function save(Request $req, Context $ctx, ?int $id): Response
    {
        [$ok, $why] = $this->catalog->saveCategory($ctx, $id, $req->str('name'), $req->str('description'), $req->ip);
        if (str_contains($req->header('accept'), 'application/json')) {
            if (!$ok) return Response::json(['ok' => false, 'error' => $why], 422);
            $row = \Bizlq\Core\Database::fetchOne('SELECT id, name FROM categories WHERE tenant_id = ? AND name = ?', [$ctx->requireBusiness(), trim($req->str('name'))]);
            if (!$row) return Response::json(['ok' => false, 'error' => 'Saved, but it could not be shown. Reload the page.'], 500);
            return Response::json(['ok' => true, 'id' => (int)$row['id'], 'name' => $row['name']]);
        }
        if (!$ok) return $this->index($req, $ctx, $why, ['name' => $req->str('name'), 'description' => $req->str('description')]);
        return Response::redirect(Urls::to('/categories'), 303)->withFlash('success', 'Category saved.');
    }
}
