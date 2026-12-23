<?php

return [
    // Public address of this app. It must match what merchants paste into Claude
    // (base_url + /api/mcp), so it is not taken from the incoming request.
    'base_url' => rtrim(env('MCP_PUBLIC_URL', 'https://myzooapi.myzoo.asia/public'), '/'),

    // The only web addresses a sign-in code may be sent to.
    'redirect_uris' => [
        'https://claude.ai/api/mcp/auth_callback',
        'https://claude.com/api/mcp/auth_callback',
    ],

    'code_minutes' => 5,
    'access_minutes' => 60,
    'refresh_days' => 90,
];
