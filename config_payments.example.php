<?php
// config_payments.php — Paystack credentials
// Keep this file OUT of version control. Prefer env vars in production.

return [
    // Pull from env first; fall back to placeholders for local dev.
    'paystack_secret_key' => getenv('PAYSTACK_SECRET_KEY') ?: 'sk_test_af48447f3ba9283182c09a6ad9a0d24eeacb85e8',
    'paystack_public_key' => getenv('PAYSTACK_PUBLIC_KEY') ?: 'pk_test_ed17c6893c5aa134e669657fe98dc2a036813590',

    'paystack_base' => 'https://api.paystack.co',
    'currency'      => 'KES',

    // ⚠️ Change the domain to your real domain (or ngrok URL while testing)
    'callback_url'  => 'https://YOURDOMAIN.com/payment_callback.php',
];