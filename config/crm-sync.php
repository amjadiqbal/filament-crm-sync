<?php

return [

    /*
    | The CRM records are pushed to. The free version ships the HubSpot driver; more drivers register with
    | CrmSync::extend().
    */
    'driver' => env('CRM_SYNC_DRIVER', 'hubspot'),

    'drivers' => [
        'hubspot' => [
            // A private-app access token from your own HubSpot account (Settings > Integrations > Private apps).
            // It is only sent to HubSpot in the Authorization header; it is never logged or shown in the panel.
            'token' => env('CRM_SYNC_HUBSPOT_TOKEN'),

            // Optional. Used for "Open in HubSpot" links; read from the account when empty.
            'portal_id' => env('CRM_SYNC_HUBSPOT_PORTAL_ID'),

            'base_url' => env('CRM_SYNC_HUBSPOT_BASE_URL', 'https://api.hubapi.com'),

            'timeout' => 15,

            // When HubSpot answers 429 during a sync in the request (not queued), wait at most this many seconds
            // and retry, up to twice. Queued syncs are released back to the queue instead.
            'max_wait_seconds' => 10,
        ],
    ],

    'queue' => [
        // false runs every sync in the request.
        'enabled' => env('CRM_SYNC_QUEUE', true),
        'connection' => env('CRM_SYNC_QUEUE_CONNECTION'),
        'name' => env('CRM_SYNC_QUEUE_NAME'),

        // Queued syncs started per second, across workers (HubSpot's private-app limit is 100-190 requests per
        // 10 seconds; one sync makes one to four requests).
        'jobs_per_second' => 4,
    ],

    // How long CRM reads (record, activity, properties) are cached, in seconds. 0 turns the cache off.
    'cache_seconds' => 300,

    'table' => 'crm_sync_links',

];
