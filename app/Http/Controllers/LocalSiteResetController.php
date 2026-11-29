<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Keystone\Admin\Services\KeystoneApiService;
use RuntimeException;

class LocalSiteResetController extends Controller
{
    private function authorizeReset(Request $request): void
    {
        abort_unless(app()->environment('local'), 404);
        abort_unless($request->user()->canPublishSite(), 403);
        abort_unless(str_ends_with((string) parse_url(config('services.keystone.url'), PHP_URL_HOST), '.local'), 403);
    }

    public function show(Request $request)
    {
        $this->authorizeReset($request);
        page()->setTitle('Reset local site');

        return view('admin.local-site-reset');
    }

    public function store(Request $request, KeystoneApiService $api)
    {
        $this->authorizeReset($request);
        $request->validate(['confirmation' => ['required', 'in:RESET']]);

        // Reset the canonical source first. If the API is unavailable, keep local data intact.
        try {
            $result = $api->post('/local-site/reset', ['confirmation' => 'RESET']);
            if (($result['reset'] ?? false) !== true) {
                throw new RuntimeException('The service did not confirm the reset.');
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['confirmation' => 'The site service could not reset the site. Local data has been kept. Please try again shortly.']);
        }

        DB::transaction(function (): void {
            $files = DB::table('content_assets')->get(['disk', 'path'])
                ->concat(DB::table('keystone_media_assets')->get(['disk', 'path']))
                ->concat(DB::table('onboardings')->selectRaw('logo_disk as disk, logo_path as path')->get());
            foreach ($files as $file) {
                if ($file->path && ! Storage::disk($file->disk ?: config('filesystems.default'))->delete($file->path)) {
                    throw new RuntimeException('An uploaded file could not be removed. Please retry the reset.');
                }
            }

            // Delete rows rather than truncate: queued jobs must never resolve a reused asset ID.
            foreach (['page_suggestions', 'content_assets', 'onboardings', 'keystone_media_assets', 'keystone_page_details', 'form_submissions'] as $table) {
                DB::table($table)->delete();
            }
            User::query()->update(['onboarded' => false]);
        });

        Cache::forget('canonical-site.published');

        return redirect()->route('keystone.admin.onboarding.show')
            ->with('status', 'Site reset. You can start again from the beginning.');
    }
}
