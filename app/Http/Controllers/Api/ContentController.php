<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\ContentFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Everything an unauthenticated visitor needs to render the front door:
 * the name on the sign, the artwork, the search snippet, the page copy on
 * the sign-in and registration screens, and whether the product is closed
 * for maintenance.
 *
 * Public by design and deliberately bounded - it serves only the `content`
 * group, which is seeded with `is_public = true` and holds page copy and
 * image references. Credentials, gateway settings and anything the
 * dashboard marks private have no path into this response.
 *
 * Image URLs come back relative to the API (`/api/v1/content/image/{key}`)
 * rather than absolute, because the React client resolves its own API
 * origin per environment. Absolute URLs baked here would be wrong for
 * anyone running the client on a different host.
 */
class ContentController extends Controller
{
    public function index(): JsonResponse
    {
        $content = [];
        $images = [];

        // One query for the whole catalogue, so rendering the front door
        // never costs a round trip per field.
        foreach (ContentFields::catalog() as $field) {
            if ($field['kind'] === 'image') {
                $path = is_string($field['value']) ? $field['value'] : '';
                $images[$field['key']] = $path === ''
                    ? null
                    : '/api/v1/content/image/'.$field['key'];

                continue;
            }

            $content[$field['key']] = $field['value'];
        }

        return response()
            ->json([
                'app_name' => $this->read('general.app_name', 'OurMonie'),
                'tagline' => $this->read('general.tagline', 'Save · Grow · Together'),
                'footer_text' => $this->read('general.footer_text', ''),
                'support_email' => $this->read('general.support_email', ''),
                'support_phone' => $this->read('general.support_phone', ''),
                'theme_color' => $this->read('branding.theme_color', '#1f66f0'),
                // The two artwork URLs an administrator types into Branding.
                // They are seeded public and validated as http(s) URLs on
                // write, so there is nothing secret in them - and without
                // them here the setting would be configurable yet inert,
                // with the product quietly falling back to its shipped mark.
                'branding' => [
                    'logo_url' => $this->externalUrl('branding.logo_url'),
                    'favicon_url' => $this->externalUrl('branding.favicon_url'),
                ],
                'seo' => [
                    'title' => (string) ($content['site_title'] ?? ''),
                    'description' => (string) ($content['meta_description'] ?? ''),
                ],
                'maintenance' => [
                    'enabled' => (bool) Setting::getValue('branding.maintenance_mode', false),
                    'message' => $this->read(
                        'branding.maintenance_message',
                        'We are undergoing scheduled maintenance. Please check back shortly.'
                    ),
                ],
                'content' => $content,
                'images' => $images,
            ])
            // The client holds this in memory for the session, so the
            // browser must never hand back a stale copy of a logo an
            // administrator has just replaced.
            ->header('Cache-Control', 'no-cache, no-store, must-revalidate');
    }

    /**
     * Stream one piece of uploaded artwork. Unauthenticated on purpose: the
     * browser requests the favicon before any session exists, and the logo
     * appears on the sign-in screen itself.
     *
     * Two guards keep this honest. Only a key that the catalogue declares
     * as artwork resolves at all, and the stored path must sit inside the
     * `content/` directory - so neither a crafted key nor a value written
     * by some other part of the system can be used to read a file this
     * endpoint was never meant to serve.
     */
    public function image(string $key): SymfonyResponse|JsonResponse
    {
        $path = (string) Setting::getValue(ContentFields::fullKey($key), '');

        if ($path === '' || ! str_starts_with($path, 'content/')) {
            return response()->json(['message' => 'No image on file.'], 404);
        }

        if (! in_array($key, ContentFields::imageKeysFromCatalog(), true)) {
            return response()->json(['message' => 'No such image.'], 404);
        }

        if (! Storage::disk('local')->exists($path)) {
            return response()->json(['message' => 'No image on file.'], 404);
        }

        return Storage::disk('local')->response($path, basename($path));
    }

    private function read(string $key, string $default): string
    {
        $value = Setting::getValue($key, $default);

        return is_string($value) ? $value : $default;
    }

    /**
     * A configured artwork URL, or an empty string.
     *
     * The write path already rejects anything that is not http(s), but a
     * value could predate that rule or have been written by hand in the
     * database, and a `javascript:` or `data:` string handed to an `src`
     * would be a hole where a logo should be. So the scheme is re-checked
     * here rather than trusted.
     */
    private function externalUrl(string $key): string
    {
        $value = $this->read($key, '');

        return preg_match('#^https?://#i', $value) === 1 ? $value : '';
    }
}
