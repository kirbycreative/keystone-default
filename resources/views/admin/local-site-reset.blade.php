<x-layouts.admin>
    <section class="panel">
        <h2>Start over from scratch</h2>
        <p>This clears this local site's onboarding and brand details, uploaded files, generated content,
            page suggestions, drafts, published versions, site settings, and form submissions for all local users.</p>
        <p>Your accounts, passwords, MFA, site address, and API connection are kept. Shared template catalogs and usage history are kept.</p>
        <p>This cannot be undone. Finish any active generation before resetting.</p>
        <form method="POST" action="{{ route('admin.local-reset.store') }}" class="margin:top:1rem">
            @csrf
            <label for="reset-confirmation">Type RESET to confirm</label>
            <input id="reset-confirmation" name="confirmation" type="text" required pattern="RESET" autocomplete="off">
            @error('confirmation')
                <p role="alert">{{ $message }}</p>
            @enderror
            <div class="margin:top:1rem">
                <button type="submit" class="btn">Reset site and start over</button>
                <a href="{{ route(auth()->user()->onboarded ? 'keystone.admin.dashboard' : 'keystone.admin.onboarding.show') }}" class="btn btn--ghost">Cancel</a>
            </div>
        </form>
    </section>
</x-layouts.admin>
