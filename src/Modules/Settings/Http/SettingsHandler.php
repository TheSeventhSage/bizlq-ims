<?php
declare(strict_types=1);

namespace Ims\Modules\Settings\Http;

use Bizlq\Core\Kernel\{Context, Form, Request, Response};
use Ims\Kernel\Pages;
use Ims\Modules\Settings\{SettingsRegistry, SettingsService};

// GET shows the business settings; POST saves them.
final class SettingsHandler
{
    public function __construct(private SettingsService $service = new SettingsService()) {}

    public function show(Request $req, Context $ctx, array $errors = [], array $old = []): Response
    {
        $settings = $this->service->forBusiness($ctx->requireBusiness());
        $sections = [];
        foreach (SettingsRegistry::schema()->all() as $key => $def) {
            if (!$ctx->can($def['ability'])) continue;
            $sections[$def['section']][$key] = $def + ['value' => $old[$key] ?? $settings->get($key)];
        }
        $brand = $ctx->can('settings.manage') ? \Ims\Modules\Settings\Branding::for($ctx->requireBusiness()) : null;
        $html = Pages::view('Settings')->render('settings', ['sections' => $sections, 'errors' => $errors, 'csrf' => \CSRF::token(), 'brand' => $brand]);
        return Pages::shell('Settings', $html, 'settings', $errors ? 422 : 200);
    }

    public function save(Request $req, Context $ctx): Response
    {
        $schema = SettingsRegistry::schema();
        $input = []; $errors = [];
        foreach ($schema->all() as $key => $def) {
            $field = str_replace('.', '__', $key);
            if (!array_key_exists($field, $req->post)) continue;
            $raw = $req->post[$field];
            if ($def['type'] === 'money') {
                // Typed by people in naira, stored as kobo integers.
                $f = Form::check(['v' => $raw], ['v' => 'required|money|min:0'], ['v' => $def['label']]);
                if (!$f->ok()) { $errors[$key] = $f->errors['v']; continue; }
                $raw = $f->get('v');
            }
            $input[$key] = $raw;
        }
        if (!$errors) [$ok, $errors] = $this->service->save($ctx, $input, $req->ip);
        if ($errors) return $this->show($req, $ctx, $errors, $input);
        $s = preg_replace('/[^a-z0-9-]/', '', (is_string($_GET['s'] ?? null) ? $_GET['s'] : ''));
        return Response::redirect(\Ims\Kernel\Urls::to('/settings') . ($s !== '' ? '?s=' . $s : ''), 303)->withFlash('success', 'Settings saved.');
    }
}
