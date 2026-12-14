<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\StudentLinkSetting;
use App\Support\PhpUploadLimits;
use App\Support\UploadLimit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function edit(): Response
    {
        $settings = StudentLinkSetting::current();

        return Inertia::render('Admin/Settings', [
            'settings' => [
                'require_registration_domain' => $settings->require_registration_domain,
                'max_upload_megabytes' => $settings->max_upload_megabytes,
                'default_upload_megabytes' => UploadLimit::DEFAULT_MEGABYTES,
                'max_upload_megabytes_ceiling' => UploadLimit::MAX_MEGABYTES,
                'server_upload_megabytes' => (int) (PhpUploadLimits::iniBytes(PhpUploadLimits::UPLOAD_MAX) / 1024 / 1024),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $bounds = __('La taille maximale doit être entre :min et :max Mo.', [
            'min' => UploadLimit::MIN_MEGABYTES,
            'max' => UploadLimit::MAX_MEGABYTES,
        ]);

        $validated = $request->validate([
            'require_registration_domain' => ['required', 'boolean'],
            'max_upload_megabytes' => [
                'required',
                'integer',
                'min:'.UploadLimit::MIN_MEGABYTES,
                'max:'.UploadLimit::MAX_MEGABYTES,
            ],
        ], [
            'max_upload_megabytes.required' => $bounds,
            'max_upload_megabytes.integer' => $bounds,
            'max_upload_megabytes.min' => $bounds,
            'max_upload_megabytes.max' => $bounds,
        ]);

        StudentLinkSetting::current()->update($validated);

        return back()->with('success', __('Paramètres enregistrés.'));
    }
}
