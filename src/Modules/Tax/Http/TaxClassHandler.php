<?php
declare(strict_types=1);

namespace Ims\Modules\Tax\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\{Pages, Urls};
use Ims\Modules\Tax\TaxService;

// Tax classes page: list, add, edit, delete, assign to categories.
final class TaxClassHandler
{
    public function __construct(private TaxService $tax = new TaxService()) {}

    public function show(Request $req, Context $ctx, ?string $error = null, array $old = []): Response
    {
        $html = Pages::view('Tax')->render('tax_classes', [
            'classes' => $this->tax->all($ctx), 'categories' => $this->tax->categories($ctx), 'kinds' => TaxService::KINDS,
            'error' => $error, 'old' => $old, 'csrf' => \CSRF::token(), 'url' => Urls::to('/tax-classes'),
        ]);
        return Pages::shell('Tax classes', $html, 'tax-classes', $error ? 422 : 200);
    }

    public function create(Request $req, Context $ctx): Response { return $this->saveAs($req, $ctx, null); }

    public function update(Request $req, Context $ctx): Response { return $this->saveAs($req, $ctx, (int)$req->param('id')); }

    public function delete(Request $req, Context $ctx): Response
    {
        [$ok, $why] = $this->tax->delete($ctx, (int)$req->param('id'), $req->ip);
        return $this->back($ok ? 'Tax class deleted.' : $why, $ok);
    }

    public function assign(Request $req, Context $ctx): Response
    {
        $class = $req->int('tax_class_id');
        [$ok, $why] = $this->tax->assignCategory($ctx, $req->int('category_id'), $class > 0 ? $class : null, $req->ip);
        return $this->back($ok ? 'Category tax class updated.' : $why, $ok);
    }

    private function saveAs(Request $req, Context $ctx, ?int $id): Response
    {
        $in = ['name' => $req->str('name'), 'rate' => $req->str('rate'), 'kind' => $req->str('kind', 'standard'),
               'is_default' => $req->str('is_default') !== '', 'is_active' => $id === null || $req->str('is_active') !== ''];
        [$ok, $why] = $this->tax->save($ctx, $id, $in, $req->ip);
        if (!$ok) return $this->show($req, $ctx, $why, $in + ['id' => $id]);
        return $this->back('Tax class saved.', true);
    }

    private function back(string $msg, bool $ok): Response
    {
        return Response::redirect(Urls::to('/tax-classes'), 303)->withFlash($ok ? 'success' : 'error', $msg);
    }
}
