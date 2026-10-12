<?php
declare(strict_types=1);

namespace Ims\Modules\Locations\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\{Pages, Urls};
use Ims\Modules\Locations\LocationService;

// Locations page: list, add, edit, switch off, delete.
final class LocationHandler
{
    public function __construct(private LocationService $locations = new LocationService()) {}

    public function show(Request $req, Context $ctx, ?string $error = null, array $old = []): Response
    {
        $html = Pages::view('Locations')->render('locations', [
            'locations' => $this->locations->all($ctx), 'error' => $error, 'old' => $old, 'csrf' => \CSRF::token(), 'url' => Urls::to('/locations'),
        ]);
        return Pages::shell('Locations', $html, 'locations', $error ? 422 : 200);
    }

    public function create(Request $req, Context $ctx): Response { return $this->saveAs($req, $ctx, null); }

    public function update(Request $req, Context $ctx): Response { return $this->saveAs($req, $ctx, (int)$req->param('id')); }

    public function delete(Request $req, Context $ctx): Response
    {
        [$ok, $why] = $this->locations->delete($ctx, (int)$req->param('id'), $req->ip);
        return Response::redirect(Urls::to('/locations'), 303)->withFlash($ok ? 'success' : 'error', $ok ? 'Location deleted.' : $why);
    }

    private function saveAs(Request $req, Context $ctx, ?int $id): Response
    {
        $name = $req->str('name'); $address = $req->str('address');
        $active = $id === null || $req->str('is_active') !== '';
        [$ok, $why] = $this->locations->save($ctx, $id, $name, $address, $active, $req->ip);
        if (!$ok) return $this->show($req, $ctx, $why, ['name' => $name, 'address' => $address]);
        return Response::redirect(Urls::to('/locations'), 303)->withFlash('success', 'Location saved.');
    }
}
