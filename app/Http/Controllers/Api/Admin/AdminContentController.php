<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\Auditor;
use App\Support\ContentFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The content manager (PRD: a layman changes anything on the site from the
 * dashboard, with no deploy).
 *
 * Every write here touches the `settings` table and nothing else. Text goes
 * through `Setting::put()`, which updates the value and never the declared
 * type, so a field cannot change shape under the form that edits it; artwork
 * is stored as a path on the private disk and served back by the public
 * image endpoint.
 *
 * The editable key set is read from the table rather than hardcoded, so a
 * field added by a later migration is immediately editable - and a crafted
 * payload naming some other setting can never write to it.
 */
class AdminContentController extends Controller
{
    /* -------------------------------- Read -------------------------------- */

    /** The whole catalogue, grouped into the sections the editor renders. */
    public function index(): JsonResponse
    {
        $sections = [];

        foreach (ContentFields::SECTIONS as $key => [$label, $description]) {
            $sections[$key] = [
                'key' => $key,
                'label' => $label,
                'description' => $description,
                'fields' => [],
            ];
        }

        foreach (ContentFields::catalog() as $field) {
            $isImage = $field['kind'] === 'image';
            $path = is_string($field['value']) ? $field['value'] : '';

            // A field whose section is no longer declared still reaches the
            // editor rather than disappearing from it.
            if (! isset($sections[$field['section']])) {
                $sections[$field['section']] = [
                    'key' => $field['section'],
                    'label' => ucfirst($field['section']),
                    'description' => '',
                    'fields' => [],
                ];
            }

            $sections[$field['section']]['fields'][] = [
                'key' => $field['key'],
                'label' => $field['label'] ?? $field['key'],
                'description' => $field['description'],
                'kind' => $field['kind'],
                'value' => $isImage ? null : $field['value'],
                'image' => $isImage && $path !== ''
                    ? '/api/v1/content/image/'.$field['key']
                    : null,
            ];
        }

        return response()->json([
            'sections' => array_values(array_filter($sections, fn (array $section) => $section['fields'] !== [])),
        ]);
    }

    /* ------------------------------- Write -------------------------------- */

    /**
     * Save every edited field in one pass. The payload is a flat list of
     * key/value pairs so the screen can stay dirty for as long as it likes
     * and send one request, exactly as the other settings screens do.
     */
    public function update(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.key' => ['required', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }

        $catalog = collect(ContentFields::catalog())->keyBy('key');
        $errors = [];
        $changes = [];

        // array_values guarantees the position in the payload is the
        // position in the error bag, whatever keys the client sent.
        foreach (array_values($request->input('items')) as $index => $item) {
            $key = is_array($item) ? ($item['key'] ?? null) : null;
            $field = is_string($key) ? $catalog->get($key) : null;

            // Only fields this screen owns, and never the artwork ones -
            // those move through the upload endpoint.
            if ($field === null || $field['kind'] === 'image') {
                $errors["items.$index.key"] = 'That field is not editable here.';

                continue;
            }

            $value = is_array($item) ? ($item['value'] ?? null) : null;
            $problem = $this->problem($field, $value);

            if ($problem !== null) {
                $errors["items.$index.value"] = $problem;

                continue;
            }

            $normalised = $field['kind'] === 'list'
                ? array_values(array_map('strval', $value))
                : (string) $value;

            $previous = $field['value'];

            if ($previous === $normalised) {
                continue;
            }

            Setting::put($field['full_key'], $normalised, 'content');
            $changes[$field['key']] = ['from' => $previous, 'to' => $normalised];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($changes !== []) {
            Auditor::record(
                'content.updated',
                'settings',
                'Page content updated: '.implode(', ', array_keys($changes)),
                array_map(fn (array $change) => $change['from'], $changes),
                array_map(fn (array $change) => $change['to'], $changes),
            );
        }

        return response()->json([
            'message' => $changes === [] ? 'Nothing to save.' : 'Content saved.',
            'updated' => array_keys($changes),
        ]);
    }

    /**
     * Replace the artwork behind one field. The previous file is removed so
     * the private disk cannot accumulate every logo ever uploaded.
     */
    public function uploadImage(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'key' => ['required', 'string', 'max:100'],
            'file' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:3072'],
        ]);

        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }

        $key = (string) $request->input('key');
        $field = $this->imageField($key);

        if ($field === null) {
            throw ValidationException::withMessages([
                'key' => 'That field does not accept an image.',
            ]);
        }

        $file = $request->file('file');
        $directory = 'content';
        $name = $key.'-'.time().'-'.bin2hex(random_bytes(6)).'.'.$file->getClientOriginalExtension();
        $path = $file->storeAs($directory, $name, 'local');

        if ($path === false) {
            throw ValidationException::withMessages([
                'file' => 'We could not store that file. Please try again.',
            ]);
        }

        $previous = (string) $field['value'];

        Setting::put($field['full_key'], $path, 'content');

        if ($previous !== '' && str_starts_with($previous, $directory.'/')) {
            Storage::disk('local')->delete($previous);
        }

        Auditor::record(
            'content.image_updated',
            'settings',
            ucfirst(str_replace('_', ' ', $key)).' image replaced',
            ['path' => $previous],
            ['path' => $path],
        );

        return response()->json([
            'message' => ucfirst(str_replace('_', ' ', $key)).' image saved.',
            'key' => $key,
            'image' => '/api/v1/content/image/'.$key,
        ]);
    }

    /** Drop the artwork and let the screen fall back to its built-in art. */
    public function destroyImage(string $key): JsonResponse
    {
        $field = $this->imageField($key);

        if ($field === null) {
            return response()->json(['message' => 'That field does not accept an image.'], 404);
        }

        $previous = (string) $field['value'];

        if ($previous === '') {
            return response()->json(['message' => 'No image on file.'], 404);
        }

        Setting::put($field['full_key'], '', 'content');

        if (str_starts_with($previous, 'content/')) {
            Storage::disk('local')->delete($previous);
        }

        Auditor::record(
            'content.image_removed',
            'settings',
            ucfirst(str_replace('_', ' ', $key)).' image removed',
            ['path' => $previous],
            [],
        );

        return response()->json(['message' => 'Image removed.', 'key' => $key]);
    }

    /* ------------------------------ Helpers ------------------------------- */

    private function imageField(string $key): ?array
    {
        $field = collect(ContentFields::catalog())->firstWhere('key', $key);

        return $field !== null && $field['kind'] === 'image' ? $field : null;
    }

    /**
     * Per-kind validation, so a message says what is actually wrong with
     * the field rather than a generic "invalid value".
     */
    private function problem(array $field, mixed $value): ?string
    {
        if ($field['kind'] === 'list') {
            if (! is_array($value)) {
                return 'List fields need one entry per row.';
            }

            if (count($value) > 8) {
                return 'Keep this list to eight entries or fewer.';
            }

            foreach ($value as $entry) {
                if (! is_string($entry) && ! is_numeric($entry)) {
                    return 'Each entry must be a line of text.';
                }

                if (mb_strlen((string) $entry) > 160) {
                    return 'Each entry must be 160 characters or fewer.';
                }
            }

            return null;
        }

        if (! is_string($value) && ! is_numeric($value)) {
            return 'This field needs text.';
        }

        $length = mb_strlen((string) $value);
        $limit = $field['kind'] === 'textarea' ? 4000 : 300;

        if ($length > $limit) {
            return 'Keep this to '.$limit.' characters or fewer.';
        }

        return null;
    }
}
