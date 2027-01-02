<?php

return [

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env('GITHUB_REDIRECT_URL'),
    ],

    // The NMR dataset browser of NMRKit: where a person who connects their account may be sent back to.
    'nmr_data' => [
        'redirects' => array_values(array_filter(array_map('trim', explode(',', (string) env('NMR_DATA_REDIRECTS', 'https://nmr-data.nmrxiv.org/api/uploads/account/return'))))),
    ],

    'orcid' => [
        'client_id' => env('ORCID_CLIENT_ID'),
        'client_secret' => env('ORCID_CLIENT_SECRET'),
        'redirect' => env('ORCID_REDIRECT_URL'),
        'environment' => env('ORCID_ENVIRONMENT', 'test'),
        'uid_fieldname' => env('ORCID_UID_FIELDNAME'),
    ],

    'twitter' => [
        'client_id' => env('TWITTER_CLIENT_ID'),
        'client_secret' => env('TWITTER_CLIENT_SECRET'),
        'redirect' => env('TWITTER_REDIRECT_URL'),
    ],

    'regapp' => [
        'client_id' => env('NFDIAAI_CLIENT_ID'),
        'client_secret' => env('NFDIAAI_CLIENT_SECRET'),
        'redirect' => env('NFDIAAI_REDIRECT_URL'), // Consider changing value to .../regapp/callback
    ],

    'eln' => [
        // SPDX id of the license applied when an ELN submission carries no usable license.
        'default_license' => env('ELN_DEFAULT_LICENSE', 'CC-BY-4.0'),
    ],

    'chemotion_tracker' => [
        'enabled' => env('CHEMOTION_TRACKER_ENABLED', false),
        'base_url' => env('CHEMOTION_TRACKER_BASE_URL', 'https://tracker-deploy.chemdev.scc.kit.edu'),
        'client_id' => env('CHEMOTION_TRACKER_CLIENT_ID', 'S8HbJdAEo--y05h4EUYblZBu-bgWkSDJrEb7kKMCpwc'),
        'username' => env('CHEMOTION_TRACKER_USERNAME', ''),
        'password' => env('CHEMOTION_TRACKER_PASSWORD', ''),
    ],

    // External chemistry / molecular data sources
    'pubchem' => [
        'base_url' => env('PUBCHEM_URL', 'https://pubchem.ncbi.nlm.nih.gov'),
        // Allow overriding the PUG REST path if needed
        'pug_rest_path' => env('PUBCHEM_PUG_PATH', '/rest/pug'),
    ],

    'chemistry_standardize' => [
        'url' => env('CHEMISTRY_STANDARDIZE_URL', 'https://api.naturalproducts.net/latest/chem/standardize'),
    ],

    'cas' => [
        'provider' => env('CAS_PROVIDER', 'CAS_CommonChemistry'),
        'api_token' => env('CAS_API_TOKEN'),
        'base_url' => env('COMMON_CHEMISTRY_URL', 'https://commonchemistry.cas.org/direct-api'),
        // The direct-api rejects keys (401) unless this x-origin header is sent
        'origin' => env('COMMON_CHEMISTRY_ORIGIN', 'https://commonchemistry.cas.org/api-overview'),
    ],
];
