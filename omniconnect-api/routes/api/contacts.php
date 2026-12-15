<?php

use App\Http\Controllers\Api\V1\Contacts\AttributeKeyController;
use App\Http\Controllers\Api\V1\Contacts\BlockedContactController;
use App\Http\Controllers\Api\V1\Contacts\ContactCommerceController;
use App\Http\Controllers\Api\V1\Contacts\ContactController;
use App\Http\Controllers\Api\V1\Contacts\ContactSourceController;
use App\Http\Controllers\Api\V1\Contacts\ContactTimelineController;
use App\Http\Controllers\Api\V1\Contacts\SegmentController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'business', 'business.required'])->group(function () {
    Route::prefix('contacts')->group(function () {
        Route::get('/', [ContactController::class, 'index']);
        Route::get('{id}', [ContactController::class, 'show'])->whereUuid('id');
        Route::middleware('role:contact_manager,operator')->group(function () {
            Route::post('/', [ContactController::class, 'store']);
            Route::patch('{id}', [ContactController::class, 'update'])->whereUuid('id');
            Route::get('{id}/activity', [ContactTimelineController::class, 'activity'])->whereUuid('id');
            Route::get('{id}/commerce', ContactCommerceController::class)->whereUuid('id');
            Route::post('{id}/notes', [ContactTimelineController::class, 'storeNote'])->whereUuid('id');
            Route::delete('{id}/notes/{noteId}', [ContactTimelineController::class, 'destroyNote'])->whereUuid(['id', 'noteId']);
        });
        Route::middleware('role:contact_manager')->group(function () {
            Route::post('bulk-delete', [ContactController::class, 'bulkDelete']);
            Route::post('import/validate', [ContactController::class, 'validateImport']);
            Route::post('import', [ContactController::class, 'import']);
            Route::post('export', [ContactController::class, 'export']);
            Route::delete('{id}', [ContactController::class, 'destroy'])->whereUuid('id');
        });
    });

    Route::prefix('attribute-keys')->group(function () {
        Route::get('names', [AttributeKeyController::class, 'names']);
        Route::get('/', [AttributeKeyController::class, 'index']);
        Route::middleware('role:contact_manager')->group(function () {
            Route::post('bulk', [AttributeKeyController::class, 'bulk']);
            Route::post('/', [AttributeKeyController::class, 'store']);
            Route::patch('{id}', [AttributeKeyController::class, 'update'])->whereUuid('id');
            Route::delete('{id}', [AttributeKeyController::class, 'destroy'])->whereUuid('id');
        });
    });

    Route::prefix('contact-sources')->group(function () {
        Route::get('/', [ContactSourceController::class, 'index']);
        Route::middleware('role:contact_manager')->group(function () {
            Route::post('/', [ContactSourceController::class, 'store']);
            Route::patch('{id}', [ContactSourceController::class, 'update'])->whereUuid('id');
            Route::delete('{id}', [ContactSourceController::class, 'destroy'])->whereUuid('id');
        });
    });

    Route::prefix('blocked-contacts')->group(function () {
        Route::get('/', [BlockedContactController::class, 'index']);
        Route::post('/', [BlockedContactController::class, 'store'])->middleware('role:operator,contact_manager');
        Route::delete('{id}', [BlockedContactController::class, 'destroyById'])->whereUuid('id')
            ->middleware('role:operator,contact_manager');
        Route::delete('{waId}', [BlockedContactController::class, 'destroy'])->where('waId', '\+?[0-9]{6,20}')
            ->middleware('role:operator,contact_manager');
    });

    Route::prefix('segments')->group(function () {
        Route::get('/', [SegmentController::class, 'index']);
        Route::get('{id}', [SegmentController::class, 'show'])->whereUuid('id');
        Route::get('{id}/contacts', [SegmentController::class, 'contacts'])->whereUuid('id');
        Route::post('feedback', [SegmentController::class, 'feedback']);
        Route::middleware('role:contact_manager,broadcast_manager')->group(function () {
            Route::post('preview', [SegmentController::class, 'preview']);
            Route::post('/', [SegmentController::class, 'store']);
            Route::patch('{id}', [SegmentController::class, 'update'])->whereUuid('id');
            Route::delete('{id}/contacts/{contactId}', [SegmentController::class, 'removeContact'])->whereUuid(['id', 'contactId']);
            Route::delete('{id}', [SegmentController::class, 'destroy'])->whereUuid('id');
        });
    });
});
