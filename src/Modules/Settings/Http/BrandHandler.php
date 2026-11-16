<?php
declare(strict_types=1);

namespace Ims\Modules\Settings\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\Urls;
use Ims\Modules\Settings\Branding;
use RuntimeException;

// Saves the logo, brand colour and the BIZLQ mark.
final class BrandHandler
{
    public function save(Request $req, Context $ctx): Response
    {
        $tid = $ctx->requireBusiness();
        $back = Response::redirect(Urls::to('/settings') . '#brand', 303);
        $color = $req->str('reset_color') === '1' ? '' : strtoupper(trim($req->str('brand_color')));
        if ($color !== '' && !Branding::validColor($color)) return $back->withFlash('error', 'Pick a colour, for example #0E9F6E.');
        $brand = Branding::for($tid);
        $powered = $req->str('brand_powered', '1') !== '0';
        if (!$powered && !$brand['enterprise']) return $back->withFlash('error', 'Only Enterprise businesses can hide the BIZLQ mark.');
        try {
            if ($req->str('remove_logo') === '1') Branding::removeLogo($tid);
            elseif (($req->files['logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) Branding::saveLogo($tid, $req->files['logo']);
        } catch (RuntimeException $e) {
            return $back->withFlash('error', $e->getMessage());
        }
        $logoOnly = !$brand['color'] && $color === '#0E9F6E';
        if (!$logoOnly) Branding::put($tid, 'brand.color', $color === '' ? null : $color, $ctx->userId);
        if ($brand['enterprise']) Branding::put($tid, 'brand.powered_by', $powered, $ctx->userId);
        \Ims\Modules\Platform\Audit::record($ctx, 'brand.change', 'setting', null, ['color' => $brand['color']], ['color' => $color ?: null, 'powered_by' => $powered], $req->ip);
        return $back->withFlash('success', 'Branding saved.');
    }
}
