<?php

/*
 * Copyright © 2017 Jesse Nicholson
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/.
 */

use App\Models\Role;
use Illuminate\Support\Facades\Auth;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
 */

Route::namespace("App\Http\Controllers")->group(function () {
    Route::get('password/reset', 'Auth\ForgotPasswordController@showLinkRequestForm')->name('password.request');
    Route::post('password/email', 'Auth\ForgotPasswordController@sendResetLinkEmail')->name('password.email');
    Route::get('password/reset/{token}', 'Auth\ResetPasswordController@showResetForm')->name('password.reset');
    Route::post('password/reset', 'Auth\ResetPasswordController@reset')->name('password.update');

    Route::get('admin/login', function () {
        return redirect()->route('login');
    });
    Route::get('login', 'Auth\LoginController@showLoginForm')->name('login');
    Route::post('login', 'Auth\LoginController@login');
    Route::post('logout', 'Auth\LoginController@logout')->name('logout');
    Route::get('admin/logout', 'Auth\LoginController@logout')->name('admin.logout');

    Route::get('login/{provider}', 'Auth\LoginController@loginWithProvider')->name('login.withSso');
    Route::get('login/callbacks/{provider}', 'Auth\LoginController@handleProviderCallback')->name('callback.sso');

    Route::group(['prefix' => 'admin', 'middleware' => ['role:admin']], function () {
        Route::get('/update', 'Admin\FilterListCrudController@triggerUpdate');
        Route::post('/update', 'Admin\FilterListCrudController@triggerUpdate');
    });

    Route::group(['prefix' => 'user', 'middleware' => ['auth', 'role:admin|user|business-owner']], function () {
        Route::get('/', function () {
            $roles = Role::all();
            return view('userhome')->with('roles', $roles);
        });
    });

    Route::get('/', function () {
        if (Auth::check()) {
            $user = Auth::user();

            if ($user->hasRole('user')) {
                return redirect('/user');
            } else {
                return redirect('/admin');
            }
        } else {
            return redirect('/login');
        }
    });

    Route::get('/update/{platform}/update.xml', 'UpdateController@retrieve');
    Route::get('update/latest/{platform}/{activationId?}', 'UpdateController@downloadLatestRelease');
    Route::get('update/releases/{activationId}/{fileName}', 'UpdateController@downloadRelease');
    Route::get('releases/{fileName}', 'UpdateController@downloadByName');

    Route::middleware(['auth.basic.once', 'role:admin|user'])->get('/update/{platform}', 'UpdateController@currentVersions');

    Route::get('/download/latest/64', function () {
        $versionSettings = DB::connection('mysql_cloudveil')->table('settings')->where('key', 'cv4w_last_version')->first();
        $version = $versionSettings->value;
        return response()->download(public_path('/releases/CloudVeilInstaller-' . $version . '-cv4w-x64.exe'));
    });

    Route::get('/download/latest/32', function () {
        $versionSettings = DB::connection('mysql_cloudveil')->table('settings')->where('key', 'cv4w_last_version')->first();
        $version = $versionSettings->value;
        return response()->download(public_path('/releases/CloudVeilInstaller-' . $version . '-cv4w-x86.exe'));
    });

    Route::get('/download/latest/mac', function () {
        $versionSettings = DB::connection('mysql_cloudveil')->table('settings')->where('key', 'cv4m_last_version')->first();
        $version = $versionSettings->value;
        return response()->download(public_path('/releases/CloudVeil-' . $version . '-macos.dmg'));
    });

    Route::get('/home', 'HomeController@index')->name('home');

});





