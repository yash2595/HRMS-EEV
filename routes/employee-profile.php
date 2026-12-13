<?php

use App\Http\Controllers\Employees\EmployeeAddressController;
use App\Http\Controllers\Employees\EmployeeEducationRecordController;
use App\Http\Controllers\Employees\EmployeeEmergencyContactController;
use App\Http\Controllers\Employees\EmployeeEmploymentHistoryController;
use App\Http\Controllers\Employees\EmployeePersonalDetailsController;
use App\Http\Middleware\Employees\EnsureEmployeeProfileOwner;
use Illuminate\Support\Facades\Route;

// Loaded inside the shared v1 group: auth:sanctum, account.eligible, workspace.context.
Route::prefix('employees/{employee}')
    ->name('api.v1.employees.')
    ->whereNumber('employee')
    ->middleware([EnsureEmployeeProfileOwner::class, 'throttle:60,1'])
    ->group(function (): void {
        Route::get('profile', [EmployeePersonalDetailsController::class, 'show'])->name('profile.show');
        Route::patch('profile', [EmployeePersonalDetailsController::class, 'update'])->name('profile.update');

        Route::get('addresses', [EmployeeAddressController::class, 'index'])->name('addresses.index');
        Route::post('addresses', [EmployeeAddressController::class, 'store'])->name('addresses.store');
        Route::patch('addresses/{record}', [EmployeeAddressController::class, 'update'])->whereNumber('record')->name('addresses.update');
        Route::delete('addresses/{record}', [EmployeeAddressController::class, 'destroy'])->whereNumber('record')->name('addresses.destroy');

        Route::get('emergency-contacts', [EmployeeEmergencyContactController::class, 'index'])->name('emergency-contacts.index');
        Route::post('emergency-contacts', [EmployeeEmergencyContactController::class, 'store'])->name('emergency-contacts.store');
        Route::patch('emergency-contacts/{record}', [EmployeeEmergencyContactController::class, 'update'])->whereNumber('record')->name('emergency-contacts.update');
        Route::delete('emergency-contacts/{record}', [EmployeeEmergencyContactController::class, 'destroy'])->whereNumber('record')->name('emergency-contacts.destroy');

        Route::get('education-records', [EmployeeEducationRecordController::class, 'index'])->name('education-records.index');
        Route::post('education-records', [EmployeeEducationRecordController::class, 'store'])->name('education-records.store');
        Route::patch('education-records/{record}', [EmployeeEducationRecordController::class, 'update'])->whereNumber('record')->name('education-records.update');
        Route::delete('education-records/{record}', [EmployeeEducationRecordController::class, 'destroy'])->whereNumber('record')->name('education-records.destroy');

        Route::get('employment-history', [EmployeeEmploymentHistoryController::class, 'index'])->name('employment-history.index');
        Route::post('employment-history', [EmployeeEmploymentHistoryController::class, 'store'])->name('employment-history.store');
        Route::patch('employment-history/{record}', [EmployeeEmploymentHistoryController::class, 'update'])->whereNumber('record')->name('employment-history.update');
    });
