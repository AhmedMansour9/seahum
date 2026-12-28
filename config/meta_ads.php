<?php

return [
    /*
     * Token of a Business Settings system user with the ads_read permission only.
     * Used by the ads:check-balance command to read how much the ad account has spent.
     */
    'access_token' => env('META_ADS_ACCESS_TOKEN'),
    'account_id' => env('META_ADS_ACCOUNT_ID'),
    'api_base_url' => env('META_ADS_API_URL', 'https://graph.facebook.com/v25.0'),
];
