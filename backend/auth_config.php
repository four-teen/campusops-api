<?php
require_once __DIR__ . '/config.php';

function synk_auth_settings(): array
{
    return [
        'allowed_domain' => strtolower(campusops_config('CAMPUSOPS_SCHOOL_DOMAIN', 'sksu.edu.ph')),
        'google_client_id' => campusops_config('CAMPUSOPS_GOOGLE_CLIENT_ID'),
        'google_client_secret' => campusops_config('CAMPUSOPS_GOOGLE_CLIENT_SECRET'),
        'google_redirect_uri' => campusops_web_origin() . '/api/auth/callback',
    ];
}

function synk_google_auth_ready(array $settings): bool
{
    return $settings['google_client_id'] !== '' && $settings['google_client_secret'] !== '';
}
