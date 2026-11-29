<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Redirect Domains
    |--------------------------------------------------------------------------
    |
    | Origins that dynamically registered OAuth clients may redirect to.
    | Registration is open to anyone, so this list is the only thing stopping
    | a client from sending authorization codes to a host it controls. List
    | the scheme and host only; matching is a prefix match with a trailing
    | slash, so "https://claude.ai" does not match "https://claude.ai.evil.com".
    |
    | Override with a comma-separated MCP_REDIRECT_DOMAINS.
    |
    */

    'redirect_domains' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MCP_REDIRECT_DOMAINS', implode(',', [
            'https://claude.ai',
            'https://claude.com',
            'http://localhost',
            'http://127.0.0.1',
        ]))),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Custom Redirect Schemes
    |--------------------------------------------------------------------------
    |
    | Non-http(s) schemes native clients may redirect to (e.g. "cursor").
    | Empty by default: Claude Code, Claude Desktop and claude.ai all use the
    | domains above.
    |
    */

    'custom_schemes' => [],

];
