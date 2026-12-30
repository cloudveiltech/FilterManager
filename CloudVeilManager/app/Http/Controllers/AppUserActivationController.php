<?php

/*
 * Copyright � 2017 Darren Wiebe
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/.
 */

namespace App\Http\Controllers;

use App\Events\ActivationBypassDenied;
use App\Events\ActivationBypassGranted;
use App\Models\AppUserActivation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AppUserActivationController extends Controller {

    public function __construct() {

    }

    /**
     * Save the user dashboard's activation editor.
     *
     * The dashboard sends the whole activation back, so only the fields it lets this user edit are
     * read; the rest is ignored. Of config_override only the site lists are taken, and they are
     * merged into the stored config so the settings the dashboard doesn't show are kept.
     *
     * @param int $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id) {
        $user = $request->user();

        if (!$user->can(['all', 'manage-own-activations'])) {
            return response()->json(['error' => 'You do not have permission to manage your own activations.'], 400);
        }

        $activation = AppUserActivation::where('id', $id)->first();
        if (is_null($activation)) {
            return response()->json(['error' => 'Could not find activation to update.'], 404);
        }

        if ($activation->user_id != $user->id && !$user->can('all')) {
            return response()->json(['error' => 'You only have permission to manage your own activations.'], 400);
        }

        $rules = ['friendly_name' => 'nullable|string|max:255'];
        if ($user->can(['all', 'manage-checkin-days'])) {
            $rules['check_in_days'] = 'nullable|integer|min:0';
        }
        if ($user->can(['all', 'manage-relaxed-policy'])) {
            $rules['bypass_quantity'] = 'nullable|integer|min:0';
            $rules['bypass_period'] = 'nullable|integer|min:0';
        }
        $input = $request->validate($rules);

        // The column isn't nullable, and a cleared input arrives as null.
        if (array_key_exists('friendly_name', $input)) {
            $input['friendly_name'] = $input['friendly_name'] ?? '';
        }
        $activation->fill($input);

        $siteLists = ['SelfModeration'];
        if ($user->can(['all', 'manage-whitelisted-sites'])) {
            $siteLists[] = 'CustomWhitelist';
        }

        $newConfig = $request->input('config_override');
        if (is_string($newConfig)) {
            $newConfig = json_decode($newConfig, true);
        }

        $config = $activation->config_override ?? [];
        foreach ($siteLists as $key) {
            if (!is_array($newConfig[$key] ?? null)) {
                continue;
            }
            $sites = array_values(array_filter(array_map(
                fn ($site) => is_string($site) ? trim($site) : '',
                $newConfig[$key]
            ), fn ($site) => $site !== ''));

            if ($key === 'SelfModeration' && !$user->canRemoveBlockedEntries()) {
                $sites = array_values(array_unique(array_merge($config[$key] ?? [], $sites)));
            }

            if (empty($sites)) {
                unset($config[$key]);
            } else {
                $config[$key] = $sites;
            }
            $activation->config_override = $config;
        }

        $activation->save();

        return response('', 204);
    }

    /**
     * Process Activation Bypass Request
     *
     * @param int $id
     * @return \Illuminate\Http\Response
     */
    public function bypass(Request $request) {
        $validator = Validator::make($request->all(), [
            'identifier' => 'required',
        ]);

        $input = $request->input();

        $passcodeEnabled = false;
        $passcode = null;

        $args = [$input['identifier']];
        $whereStatement = "identifier = ?";

        if (!empty($input['device_id'])) {
            $whereStatement .= " and device_id = ?";
            $args[] = $input['device_id'];
        }

        // Get Specific Activation with $identifier
        $activation = AppUserActivation::whereRaw($whereStatement, $args)->first();
        if (!$activation) {
            return response('', 401);
        }

        $bypass_permitted = 0;
        if (is_null($activation->bypass_quantity)) {
            $user_id = $activation->user_id;
            $user = User::where('id', $user_id)->first();

            if ($user->group_id == -1) {
                // group is not assigned to user.
                $arr_output = array(
                    "allowed" => false,
                    "message" => "Request denied.",
                );
                return response()->json($arr_output);
            } else {
                // group is assigned
                $group = $user->group()->first();

                $user_config = $user->config_override;
                $app_cfg = $group->app_cfg;

                if (!is_null($user_config)) {
                    foreach ($user_config as $key => $value) {
                        $app_cfg[$key] = $value;
                    }
                }

                if (is_null($app_cfg["BypassesPermitted"])) {
                    $bypass_permitted = 0;
                } else {
                    $bypass_permitted = $app_cfg["BypassesPermitted"];
                }

                if ($user->enable_relaxed_policy_passcode) {
                    $passcodeEnabled = true;
                    $passcode = $user->relaxed_policy_passcode;
                }
            }

        } else {
            $bypass_permitted = $activation->bypass_quantity;
        }

        // Check current status
        $bypass_used = $activation->bypass_used;
        if ($request->has('check_only')) {
            $arr_output = array(
                "used" => $bypass_used,
                "permitted" => $bypass_permitted,
            );
            return response()->json($arr_output);
        } else {
            // Check to see if user has passcode.
            $isAuthorized = false;
            if ($passcodeEnabled) {
                $enteredPasscode = null;
                if ($request->has('passcode')) {
                    $enteredPasscode = $request->input('passcode');
                }

                if ($passcode == $enteredPasscode) {
                    $isAuthorized = true;
                }
            } else {
                $isAuthorized = true;
            }

            if (!$isAuthorized) {
                $arr_output = array(
                    "allowed" => false,
                    "message" => "Request denied. You entered an incorrect passcode.",
                    "used" => $activation->bypass_used,
                    "permitted" => $bypass_permitted
                );

                try {
                    event(new ActivationBypassDenied($activation));
                } catch (\Exception $e) {
                    Log::error($e);
                }

                return response()->json($arr_output);
            } elseif ($bypass_permitted > $bypass_used) {
                $activation->bypass_used++;
                $activation->save();

                // status : granted
                $arr_output = array(
                    "allowed" => true,
                    "message" => "Request granted. Used " . $activation->bypass_used . " out of " . $bypass_permitted . ".",
                    "used" => $activation->bypass_used,
                    "permitted" => $bypass_permitted,
                );

                // Trigger of bypass_granted
                try {
                    event(new ActivationBypassGranted($activation));
                } catch (\Exception $e) {
                    Log::error($e);
                }

                return response()->json($arr_output);
            } else {
                // status: denied
                $arr_output = array(
                    "allowed" => false,
                    "message" => "Request denied. You have already used  " . $bypass_used . " out of " . $bypass_permitted . ".",
                    "used" => $bypass_used,
                    "permitted" => $bypass_permitted,
                );
                // Trigger of bypass_denied
                try {
                    event(new ActivationBypassDenied($activation));
                } catch (\Exception $e) {
                    Log::error($e);
                }

                return response()->json($arr_output);
            }
        }
    }
}
