@component('mail.layouts.branded-text', [
    'actionUrl' => $url,
    'actionText' => 'Confirm my email address',
    'footer' => 'You’re getting this because this address was used to create or update an '.config('brand.name').' account.',
])
Confirm your email address

Open the link below to confirm this is your address. Your collection opens once it is confirmed.

The link works for {!! $minutes !!} minutes; you can ask for a new one from the app. If you didn’t create an account, ignore this email.
@endcomponent
