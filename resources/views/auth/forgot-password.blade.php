<?php page()->id = 'forgot-password'; ?>

<x-layouts.kc-default title="Set your password">
    <div class="account-login-page">
        <section class="account-login-card">
            <x-keystone::brand-logo class="account-login-logo" />
            <p class="eyebrow">Keystone account</p>
            <h1>Set your password.</h1>
            <p>Enter your account email and we will send a single-use setup link.</p>

            <form class="lead-form admin-login-form" method="POST" action="{{ route('password.email') }}">
                @csrf

                <x-keystone::flash />

                <input-text name="email" type="email" label="Email" value="{{ old('email') }}" autocomplete="email" validation="required|email" autofocus></input-text>
                <input-button class="form-button" type="submit" label="Send setup link"></input-button>
                <a href="{{ route('login') }}">Return to sign in</a>
            </form>
        </section>
    </div>
</x-layouts.kc-default>
