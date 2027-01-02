<?php

use App\Http\Controllers\API\AssignmentValidationController;
use App\Http\Controllers\API\Auth\LoginController;
use App\Http\Controllers\API\Auth\RegisterController;
use App\Http\Controllers\API\Auth\UserController;
use App\Http\Controllers\API\Auth\VerificationController;
use App\Http\Controllers\API\DataController;
use App\Http\Controllers\API\ELNController;
use App\Http\Controllers\API\FileSystemController;
use App\Http\Controllers\API\NmriumController;
use App\Http\Controllers\API\Schemas\Bioschemas\BioschemasController;
use App\Http\Controllers\API\Schemas\Bioschemas\DataCatalogController;
use App\Http\Controllers\API\Schemas\DataCite\DataCiteController;
use App\Http\Controllers\API\Schemas\DataCite\DOIController;
use App\Http\Controllers\API\SearchController;
use App\Http\Controllers\API\SpectrumQueryController;
use App\Http\Controllers\ConnectBrowserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// routes/api.php
Route::prefix('auth')->group(function () {
    Route::post('/login', [LoginController::class, 'login']);
    Route::post('/register', [RegisterController::class, 'register']);
    Route::middleware(['auth:sanctum'])->group(function () {
        Route::get('/logout', [LoginController::class, 'logout']);
        Route::get('/user/info', [UserController::class, 'info']);
        Route::get('/email/resend', [VerificationController::class, 'resend']);
    });
});

Route::prefix('v1')->group(function () {

    Route::prefix('search')->name('api.search.')->group(function () {
        Route::get('catalog', [SearchController::class, 'catalog'])->name('catalog');
        Route::get('metadata', [SearchController::class, 'metadata'])->name('metadata');
        Route::get('metadata/facets', [SearchController::class, 'metadataFacets'])->name('metadata.facets');
        Route::get('metadata/stats', [SearchController::class, 'metadataStats'])->name('metadata.stats');
        Route::get('spectra', [SearchController::class, 'spectra'])->name('spectra');
        Route::post('spectra/parse', [SpectrumQueryController::class, 'parseFile'])
            ->middleware('throttle:spectra-parse')
            ->name('spectra.parse');
        Route::post('spectra/peaks', [SpectrumQueryController::class, 'parsePeaks'])->name('spectra.peaks');
        Route::get('spectra/example', [SpectrumQueryController::class, 'example'])->name('spectra.example');
        Route::post('compounds/{smiles?}', [SearchController::class, 'search'])->name('compounds');
    });

    // Deprecated search routes (backward compatibility)
    Route::get('text-search', [SearchController::class, 'catalogTextSearchLegacy'])->name('api.text-search');
    Route::get('search', [SearchController::class, 'catalogLegacy'])->name('api.search.legacy.catalog');
    Route::post('search/{smiles?}', [SearchController::class, 'searchLegacy'])->name('api.search.legacy.compounds');

    Route::prefix('files')->group(function () {
        Route::get('/children/{file}', [FileSystemController::class, 'children']);
    });

    // What the NMR dataset browser may use here, and its tokens
    Route::get('{eln}/features', [ELNController::class, 'features'])->name('eln.features');
    Route::post('nmr-data/token', [ConnectBrowserController::class, 'token'])
        ->middleware('throttle:20,1')
        ->name('connect.nmr-data.token');
    Route::delete('nmr-data/token', [ConnectBrowserController::class, 'revoke'])
        ->middleware('auth:sanctum')
        ->name('connect.nmr-data.revoke');

    // ELN Upload Route - Protected and constrained
    Route::post('{eln}/upload', [ELNController::class, 'upload'])
        ->middleware('auth:sanctum')
        ->name('eln.upload');

    // ELN Status Route - Protected and constrained
    Route::get('{eln}/status/{external_id}', [ELNController::class, 'status'])
        ->middleware('auth:sanctum')
        ->name('eln.status');

    Route::get('/list/{model}', [DataController::class, 'all'])
        ->name('public.api.projects');

    Route::get('samples/{study}/nmriumInfo', [NmriumController::class, 'sample'])
        ->where('study', '([0-9]+|(NMRXIV:)?(S|s)[0-9]+)')
        ->name('api.samples.nmrium');

    Route::get('datasets/{dataset}/nmriumInfo', [NmriumController::class, 'dataset'])
        ->where('dataset', '([0-9]+|(NMRXIV:)?(D|d)[0-9]+)')
        ->name('api.datasets.nmrium');

    Route::get('samples/{study}/assignment-validation', [AssignmentValidationController::class, 'sample'])
        ->where('study', '([0-9]+|(NMRXIV:)?(S|s)[0-9]+)')
        ->name('api.samples.assignment-validation');

    Route::post('quickcheck', [AssignmentValidationController::class, 'quickcheck'])
        ->middleware('throttle:assignment-quickcheck')
        ->name('api.quickcheck');

    Route::get('/{id}', [DataController::class, 'id'])
        ->name('public.api.project');

    Route::prefix('schemas')->group(function () {
        Route::prefix('bioschemas')->group(function () {
            Route::get('/', [DataCatalogController::class, 'dataCatalogSchema'])->name('bioschemas.datacatalog');
            // Route::get('/{username}/{project}/{study?}/{dataset?}', [BioschemasController::class, 'modelSchemaByName'])->name('bioschemas.model');
            Route::get('/{id}', [BioschemasController::class, 'modelSchemaByID'])->name('bioschemas.id');
        });

        Route::prefix('datacite')->group(function () {
            // Route::get('/{username}/{project}/{study?}/{dataset?}', [DataCiteController::class, 'modelSchemaByName']);
            Route::get('/{id}', [DataCiteController::class, 'modelSchemaByID']);
            // Commented out DOI update route, as it could be security risk if left unprotected, also its not exposed via Swagger currently and the endpoint shares the same path pattern as the datacite GET route.
            // Route::put('/{id}', [DOIController::class, 'update']);
        });
    });
});
