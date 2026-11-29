<?php
/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Jeedom is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
 */

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');

if (!isConnect('admin')) {
    throw new Exception('{{401 - Unauthorized access}}');
}

// Check server-side whether secrets and certificates are stored without ever exposing them to the DOM.
$certDir = geelyconnect::getCertDir();
$hasStoredPassword = !empty(config::byKey('password', 'geelyconnect', ''));
$hasUnlockPin = !empty(config::byKey('unlock_pin', 'geelyconnect', ''));
$hasCaCert = file_exists($certDir . '/ca.crt');
$hasMtlsCert = file_exists($certDir . '/client.crt') && file_exists($certDir . '/client.key');
$sessionFile = $certDir . '/session.json';
$sessionJson = file_exists($sessionFile) ? json_decode((string) file_get_contents($sessionFile), true) : array();
$hasSession = is_array($sessionJson) && (!empty($sessionJson['access_token']) || !empty($sessionJson['refresh_token']));
$sessionState = (string) config::byKey('session_state', 'geelyconnect', 'unknown');
?>

<form class="form-horizontal">
    <fieldset>
        <legend><i class="fas fa-user-shield"></i> {{Geely Account &amp; Authentication}}</legend>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Email / Username}}
                <sup><i class="fas fa-question-circle tooltips" title="{{Your Geely Connect / Global account email address.}}"></i></sup>
            </label>
            <div class="col-md-6">
                <input type="text" class="configKey form-control" id="geelyconnect_username_input" data-l1key="username" autocomplete="username" placeholder="user@example.com" />
            </div>
        </div>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Password (Optional)}}
                <sup><i class="fas fa-question-circle tooltips" title="{{Optional for Geely Global accounts that use passwordless Email OTP. Stored encrypted on the server.}}"></i></sup>
            </label>
            <div class="col-md-6">
                <div class="input-group">
                    <input type="password"
                           id="geelyconnect_password_input"
                           class="form-control"
                           autocomplete="new-password"
                           value=""
                           data-has-password="<?php echo $hasStoredPassword ? '1' : '0'; ?>"
                           placeholder="<?php echo $hasStoredPassword ? '{{Password saved (enter a new one to replace)}}' : '{{Leave blank if using Email OTP login}}'; ?>" />
                    <span class="input-group-addon">
                        <?php if ($hasStoredPassword) : ?>
                            <span class="label label-success"><i class="fas fa-lock"></i> {{Configured}}</span>
                        <?php else : ?>
                            <span class="label label-warning"><i class="fas fa-unlock"></i> {{Not set}}</span>
                        <?php endif; ?>
                    </span>
                </div>
            </div>
        </div>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Region}}
                <sup><i class="fas fa-question-circle tooltips" title="{{Select the Geely cloud region matching your vehicle account.}}"></i></sup>
            </label>
            <div class="col-md-4">
                <select class="configKey form-control" data-l1key="region">
                    <option value="EU">{{Europe (EU)}}</option>
                    <option value="GLOBAL">{{Global (GLOBAL)}}</option>
                    <option value="US">{{Americas (US)}}</option>
                    <option value="APAC">{{Asia-Pacific (APAC)}}</option>
                </select>
            </div>
        </div>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Country Code (ISO-2)}}
                <sup><i class="fas fa-question-circle tooltips" title="{{2-letter country code used by Geely Global (e.g., ES, GB, DE, IL).}}"></i></sup>
            </label>
            <div class="col-md-2">
                <input type="text" class="configKey form-control" id="geelyconnect_country_input" data-l1key="country_code" maxlength="2" placeholder="ES" style="text-transform:uppercase;" />
            </div>
        </div>

        <legend><i class="fas fa-certificate"></i> {{Login Sequence}}</legend>

        <div class="form-group">
            <div class="col-md-offset-4 col-md-6">
                <div class="alert alert-info" style="margin-bottom:12px;padding:10px 14px;font-size:13px;">
                    <strong><i class="fas fa-list-ol"></i> {{How to connect your Geely account:}}</strong>
                    <ol style="margin:6px 0 0 0;padding-left:18px;">
                        <li>{{Fill in your <b>Email</b>, <b>Region</b> and <b>Country Code</b> above, then click <b>Save</b>.}}</li>
                        <li>{{Make sure the <b>Daemon</b> is running (green OK). If not, click <b>(Re)Start</b> in the Daemon section and wait for it to turn green.}}</li>
                        <li>{{Click <b>Fetch &amp; Pin Server CA</b> (only needed once).}}</li>
                        <li>{{Click <b>Start Login &amp; Send OTP</b> → solve the verification puzzle → an OTP code will be sent to your email.}}</li>
                        <li>{{Enter the 6-digit code and click <b>Verify OTP</b>. The mTLS certificate will be provisioned automatically.}}</li>
                        <li>{{Done! The daemon will start polling your vehicle data. No restart needed.}}</li>
                    </ol>
                </div>
            </div>
        </div>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Session Status}}</label>
            <div class="col-md-6">
                <?php if ($hasCaCert) : ?>
                    <span class="label label-success"><i class="fas fa-shield-alt"></i> {{CA Pinned}}</span>
                <?php else : ?>
                    <span class="label label-warning"><i class="fas fa-exclamation-triangle"></i> {{CA Not Pinned}}</span>
                <?php endif; ?>
                <?php if ($hasMtlsCert) : ?>
                    <span class="label label-success"><i class="fas fa-check-circle"></i> {{mTLS Provisioned}}</span>
                <?php else : ?>
                    <span class="label label-default"><i class="fas fa-info-circle"></i> {{mTLS Not Set}}</span>
                <?php endif; ?>
                <?php if ($hasSession) : ?>
                    <span class="label label-success"><i class="fas fa-key"></i> {{Session Active}}</span>
                <?php else : ?>
                    <span class="label label-default"><i class="fas fa-key"></i> {{No Session}}</span>
                <?php endif; ?>
                <?php if ($sessionState === 'invalid') : ?>
                    <span class="label label-danger"><i class="fas fa-user-slash"></i> {{Session Invalidated — Repeat steps 4 and 5 to reconnect}}</span>
                <?php endif; ?>
            </div>
        </div>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Step 3: Pin Geely Server CA}}
                <sup><i class="fas fa-question-circle tooltips" title="{{One-time setup. Downloads the Geely server TLS certificate so the plugin can communicate securely. No daemon restart needed after this.}}"></i></sup>
            </label>
            <div class="col-md-6">
                <button type="button" class="btn btn-primary" id="bt_geelyconnect_fetch_ca">
                    <i class="fas fa-download"></i> {{Fetch &amp; Pin Server CA Certificate}}
                </button>
                <span id="geelyconnect_ca_fingerprint" style="margin-left:8px;font-size:11px;color:#94a3b8;"></span>
            </div>
        </div>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Step 4: Start Login &amp; Send OTP}}
                <sup><i class="fas fa-question-circle tooltips" title="{{A verification puzzle will appear. Solve it to prove you are human. The plugin never solves it automatically. After solving, a 6-digit code is sent to your email.}}"></i></sup>
            </label>
            <div class="col-md-6">
                <button type="button" class="btn btn-info" id="bt_geelyconnect_request_otp">
                    <i class="fas fa-envelope"></i> {{Start Login &amp; Send 6-Digit OTP}}
                </button>
                <div id="geelyconnect_captcha_box" style="margin-top:8px;"></div>
            </div>
        </div>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Step 5: Verify OTP &amp; Connect}}
                <sup><i class="fas fa-question-circle tooltips" title="{{Enter the 6-digit code you received by email. The plugin will verify it and automatically provision the mTLS certificate. No daemon restart needed.}}"></i></sup>
            </label>
            <div class="col-md-4">
                <div class="input-group">
                    <input type="text" id="geelyconnect_otp_input" class="form-control" maxlength="6" placeholder="123456" autocomplete="one-time-code" />
                    <span class="input-group-btn">
                        <button type="button" class="btn btn-success" id="bt_geelyconnect_verify_otp">
                            <i class="fas fa-key"></i> {{Verify OTP}}
                        </button>
                    </span>
                </div>
            </div>
        </div>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Manual Certificate / Token Import}}
                <sup><i class="fas fa-question-circle tooltips" title="{{Optional: paste PEM certificates or session tokens directly. Saved with 0600 permissions and never echoed back.}}"></i></sup>
            </label>
            <div class="col-md-6">
                <a class="btn btn-default btn-sm" role="button" data-toggle="collapse" href="#geelyconnect_manual_certs" aria-expanded="false">
                    <i class="fas fa-file-signature"></i> {{Open Built-in Certificate &amp; Token Manager}}
                </a>
                <div class="collapse" id="geelyconnect_manual_certs" style="margin-top:10px;">
                    <div class="well" style="padding:12px;">
                        <label>{{Custom CA Certificate (PEM - ca.crt)}}</label>
                        <textarea id="geelyconnect_ca_crt" class="form-control" rows="3" placeholder="-----BEGIN CERTIFICATE-----"></textarea>
                        <br>
                        <label>{{mTLS Client Certificate (PEM - client.crt)}}</label>
                        <textarea id="geelyconnect_client_crt" class="form-control" rows="3" placeholder="-----BEGIN CERTIFICATE-----"></textarea>
                        <br>
                        <label>{{mTLS Client Private Key (PEM - client.key)}}</label>
                        <textarea id="geelyconnect_client_key" class="form-control" rows="3" placeholder="-----BEGIN PRIVATE KEY-----"></textarea>
                        <br>
                        <label>{{Access Token (optional)}}</label>
                        <input type="password" id="geelyconnect_access_token" class="form-control" autocomplete="off" placeholder="{{Paste access_token}}" />
                        <br>
                        <label>{{Refresh Token (optional)}}</label>
                        <input type="password" id="geelyconnect_refresh_token" class="form-control" autocomplete="off" placeholder="{{Paste refresh_token}}" />
                        <br>
                        <button type="button" class="btn btn-success btn-sm" id="bt_geelyconnect_save_certs">
                            <i class="fas fa-save"></i> {{Save Certificates &amp; Tokens}}
                        </button>
                        <button type="button" class="btn btn-info btn-sm" id="bt_geelyconnect_provision_mtls" style="margin-left:6px;">
                            <i class="fas fa-id-card"></i> {{Provision mTLS via Local CSR}}
                        </button>
                        <button type="button" class="btn btn-danger btn-sm" id="bt_geelyconnect_clear_certs" style="margin-left:6px;">
                            <i class="fas fa-trash"></i> {{Clear All Certificates}}
                        </button>
                        <hr style="margin:12px 0;">
                        <label>{{Endpoint Overrides (data/endpoints.json, optional)}}</label>
                        <textarea id="geelyconnect_endpoints_json" class="form-control" rows="4" placeholder='{"auth":{"send_code":"/auth/account/code/send"}}'></textarea>
                        <br>
                        <button type="button" class="btn btn-default btn-xs" id="bt_geelyconnect_load_endpoints">
                            <i class="fas fa-sync"></i> {{Load Current Overrides}}
                        </button>
                        <button type="button" class="btn btn-primary btn-xs" id="bt_geelyconnect_save_endpoints" style="margin-left:6px;">
                            <i class="fas fa-save"></i> {{Save Endpoint Overrides}}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <legend><i class="fas fa-cogs"></i> {{Polling &amp; Daemon Settings}}</legend>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Polling Interval (minutes)}}
                <sup><i class="fas fa-question-circle tooltips" title="{{How often the daemon fetches vehicle telemetry (minimum 1 minute).}}"></i></sup>
            </label>
            <div class="col-md-4">
                <input type="number" class="configKey form-control" data-l1key="poll_interval" min="1" max="1440" placeholder="5" />
            </div>
        </div>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Local Socket Port}}
                <sup><i class="fas fa-question-circle tooltips" title="{{Localhost-only TCP port (127.0.0.1) used for PHP-to-daemon communication. Default: 55099.}}"></i></sup>
            </label>
            <div class="col-md-4">
                <input type="number" class="configKey form-control" data-l1key="socketport" min="1024" max="65535" placeholder="55099" />
            </div>
        </div>

        <legend><i class="fas fa-shield-alt"></i> {{Security Safeguards &amp; Private Update Alerts}}</legend>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Optional Unlock PIN}}
                <sup><i class="fas fa-question-circle tooltips" title="{{Optional confirmation PIN required before executing door/trunk unlock commands. Leave blank to keep existing PIN.}}"></i></sup>
            </label>
            <div class="col-md-6">
                <div class="input-group">
                    <input type="password"
                           id="geelyconnect_pin_input"
                           class="form-control"
                           autocomplete="off"
                           value=""
                           placeholder="<?php echo $hasUnlockPin ? '{{PIN saved (enter new PIN to replace)}}' : '{{Optional 4-8 digit PIN}}'; ?>" />
                    <span class="input-group-btn">
                        <button type="button" class="btn btn-default" id="bt_geelyconnect_clear_pin" title="{{Clear saved unlock PIN}}">
                            <i class="fas fa-eraser"></i> {{Clear PIN}}
                        </button>
                    </span>
                </div>
            </div>
        </div>

        <div class="form-group">
            <label class="col-md-4 control-label">{{Private Notification Command}}
                <sup><i class="fas fa-question-circle tooltips" title="{{Optional Jeedom action command (e.g., Telegram, Pushover, Mail) to notify you privately when a Python or upstream dependency updates.}}"></i></sup>
            </label>
            <div class="col-md-6">
                <div class="input-group">
                    <input type="text" class="configKey form-control" data-l1key="notify_cmd" placeholder="#1234# ({{Optional Jeedom message command ID}})" />
                    <span class="input-group-btn">
                        <button type="button" class="btn btn-default" id="bt_geelyconnect_check_deps" title="{{Check dependency updates now}}">
                            <i class="fas fa-sync"></i> {{Check Updates}}
                        </button>
                    </span>
                </div>
            </div>
        </div>
    </fieldset>
</form>

<script>
    function geelyconnect_postSaveConfiguration() {
        var passwordVal = document.getElementById('geelyconnect_password_input').value;
        var pinVal = document.getElementById('geelyconnect_pin_input').value;

        if (passwordVal !== '' || pinVal !== '') {
            $.ajax({
                type: 'POST',
                url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
                data: {
                    action: 'saveCredentials',
                    password: passwordVal,
                    unlock_pin: pinVal
                },
                dataType: 'json',
                error: function (request, status, error) {
                    handleAjaxError(request, status, error);
                },
                success: function (data) {
                    if (data.state !== 'ok') {
                        $('#div_alert').showAlert({message: data.result, level: 'danger'});
                        return;
                    }
                    document.getElementById('geelyconnect_password_input').value = '';
                    document.getElementById('geelyconnect_pin_input').value = '';
                    $('#div_alert').showAlert({message: '{{Credentials saved securely.}}', level: 'success'});
                }
            });
        }
    }

    $('#bt_geelyconnect_fetch_ca').off('click').on('click', function () {
        $.ajax({
            type: 'POST',
            url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
            data: {
                action: 'fetchServerCa',
                region: $('select[data-l1key="region"]').val()
            },
            dataType: 'json',
            error: function (request, status, error) {
                handleAjaxError(request, status, error);
            },
            success: function (data) {
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                $('#geelyconnect_ca_fingerprint').text('Pinned ' + data.result.host + ' (SHA256: ' + data.result.sha256.substring(0, 16) + '...)');
                $('#div_alert').showAlert({message: '{{Server CA certificate pinned securely. Please restart the daemon.}}', level: 'success'});
            }
        });
    });

    $('#bt_geelyconnect_save_certs').off('click').on('click', function () {
        $.ajax({
            type: 'POST',
            url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
            data: {
                action: 'saveCertificates',
                ca_crt: $('#geelyconnect_ca_crt').val(),
                client_crt: $('#geelyconnect_client_crt').val(),
                client_key: $('#geelyconnect_client_key').val(),
                access_token: $('#geelyconnect_access_token').val(),
                refresh_token: $('#geelyconnect_refresh_token').val()
            },
            dataType: 'json',
            error: function (request, status, error) {
                handleAjaxError(request, status, error);
            },
            success: function (data) {
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                $('#geelyconnect_ca_crt, #geelyconnect_client_crt, #geelyconnect_client_key, #geelyconnect_access_token, #geelyconnect_refresh_token').val('');
                $('#div_alert').showAlert({message: '{{Certificates and tokens saved securely (0600). Restart the daemon to apply.}}', level: 'success'});
            }
        });
    });

    $('#bt_geelyconnect_clear_certs').off('click').on('click', function () {
        if (!window.confirm('{{Remove all stored CA, mTLS certificates, and session tokens?}}')) {
            return;
        }
        $.ajax({
            type: 'POST',
            url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
            data: {action: 'clearCertificates'},
            dataType: 'json',
            error: function (request, status, error) {
                handleAjaxError(request, status, error);
            },
            success: function (data) {
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                $('#div_alert').showAlert({message: '{{All certificates and session tokens cleared.}}', level: 'success'});
            }
        });
    });

    var _geelyconnect_captcha_id = null;

    function sendOtpRequest(captchaResult) {
        var result = captchaResult || {};
        // Always attach the captcha_id so the backend can validate the solved token.
        if (_geelyconnect_captcha_id && !result.captcha_id) {
            result.captcha_id = _geelyconnect_captcha_id;
        }
        $('#geelyconnect_captcha_box').html('<i class="fas fa-spinner fa-spin"></i> {{Sending OTP request...}}');
        $.ajax({
            type: 'POST',
            url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
            data: {
                action: 'requestOtp',
                email: $('#geelyconnect_username_input').val(),
                country_code: $('#geelyconnect_country_input').val(),
                captcha: JSON.stringify(result)
            },
            dataType: 'json',
            error: function (request, status, error) {
                $('#geelyconnect_captcha_box').empty();
                handleAjaxError(request, status, error);
            },
            success: function (data) {
                $('#geelyconnect_captcha_box').empty();
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                _geelyconnect_captcha_id = null;
                $('#div_alert').showAlert({message: '{{OTP verification email sent! Enter the 6-digit code below and click Verify OTP.}}', level: 'success'});
                $('#geelyconnect_otp_input').focus();
            }
        });
    }

    function renderInteractiveCaptcha(captcha) {
        var $box = $('#geelyconnect_captcha_box').empty();
        if (!captcha || captcha.type === 'none') {
            sendOtpRequest({});
            return;
        }

        if (captcha.type === 'geetest_v4' && captcha.captcha_id) {
            _geelyconnect_captcha_id = captcha.captcha_id;
            $box.html(
                '<div class="alert alert-info" style="margin-top:6px;padding:10px;">' +
                '<i class="fas fa-shield-alt"></i> {{A verification window will open. Solve the puzzle, then the OTP will be sent automatically.}}' +
                '</div>' +
                '<div id="geelyconnect_gt_container" style="margin-top:6px;min-height:40px;">' +
                '<i class="fas fa-spinner fa-spin"></i> {{Opening verification window...}}' +
                '</div>'
            );
            // Build a self-contained HTML page and open it as a Blob URL.
            // This bypasses Jeedom's Content Security Policy which blocks geetest.com scripts,
            // and avoids 403 Forbidden on direct PHP file access.
            var popupHtml = '<!DOCTYPE html><html><head><meta charset="utf-8">' +
                '<title>Geely Connect — Verification</title>' +
                '<style>' +
                '*{box-sizing:border-box;margin:0;padding:0}' +
                'body{font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;' +
                'background:#1a1d23;color:#e2e8f0;display:flex;flex-direction:column;align-items:center;' +
                'justify-content:center;min-height:100vh;padding:20px}' +
                '.card{background:#2d3748;border-radius:12px;padding:28px 32px;max-width:420px;width:100%;' +
                'text-align:center;box-shadow:0 4px 24px rgba(0,0,0,.4)}' +
                '.card h2{font-size:18px;margin-bottom:6px;color:#63b3ed}' +
                '.card p{font-size:13px;color:#a0aec0;margin-bottom:16px}' +
                '#cc{min-height:80px;display:flex;align-items:center;justify-content:center}' +
                '.sp{border:3px solid #4a5568;border-top:3px solid #63b3ed;border-radius:50%;' +
                'width:32px;height:32px;animation:s .8s linear infinite}' +
                '@keyframes s{to{transform:rotate(360deg)}}' +
                '.st{margin-top:14px;font-size:13px}.ok{color:#68d391}.er{color:#fc8181}' +
                '</style></head><body><div class="card">' +
                '<h2>&#128274; Geely Connect</h2>' +
                '<p>Solve the puzzle below. This window will close automatically.</p>' +
                '<div id="cc"><div class="sp"></div></div>' +
                '<div id="sm" class="st"></div></div>' +
                '<script src="https://static.geetest.com/v4/gt4.js"><\/script>' +
                '<script>' +
                '(function(){var cc=document.getElementById("cc"),sm=document.getElementById("sm");' +
                'if(typeof initGeetest4!=="function"){sm.className="st er";' +
                'sm.textContent="Failed to load GeeTest. Check network.";return}' +
                'initGeetest4({captchaId:"' + captcha.captcha_id + '",product:"bind",language:"en"},' +
                'function(o){o.onReady(function(){cc.innerHTML="";o.showCaptcha()});' +
                'o.onSuccess(function(){var v=o.getValidate();' +
                'if(window.opener&&!window.opener.closed){' +
                'window.opener.postMessage({type:"geelyconnect_captcha_result",data:v},"*");' +
                'sm.className="st ok";sm.textContent="\\u2713 Verification complete!";' +
                'setTimeout(function(){window.close()},1200)}' +
                'else{sm.className="st er";sm.textContent="Parent window closed. Try again."}});' +
                'o.onError(function(e){sm.className="st er";' +
                'sm.textContent="GeeTest error: "+(e&&e.error_code?e.error_code:"unknown")});' +
                'o.onClose(function(){sm.className="st";sm.textContent="Dismissed. Reload to retry."})})})();' +
                '<\/script></body></html>';
            var blob = new Blob([popupHtml], {type: 'text/html'});
            var blobUrl = URL.createObjectURL(blob);
            var captchaPopup = window.open(blobUrl, 'geelyconnect_captcha', 'width=460,height=520,scrollbars=no,resizable=yes');
            URL.revokeObjectURL(blobUrl);
            if (!captchaPopup || captchaPopup.closed) {
                $('#geelyconnect_gt_container').html(
                    '<div class="alert alert-warning">' +
                    '<i class="fas fa-window-restore"></i> ' +
                    '{{Popup blocked! Please allow popups for this site in your browser, then click the button again.}}' +
                    '</div>'
                );
                return;
            }
            // Listen for the solved captcha result from the popup window.
            function _onCaptchaMessage(event) {
                if (event.data && event.data.type === 'geelyconnect_captcha_result') {
                    window.removeEventListener('message', _onCaptchaMessage);
                    $('#geelyconnect_gt_container').html(
                        '<span style="color:#68d391;"><i class="fas fa-check-circle"></i> {{Verification complete! Sending OTP...}}</span>'
                    );
                    sendOtpRequest(event.data.data);
                }
            }
            window.addEventListener('message', _onCaptchaMessage);
            return;
        }

        if (captcha.type === 'geetest_v3' && captcha.gt && captcha.challenge) {
            $box.html(
                '<div class="alert alert-info" style="margin-top:6px;padding:10px;">' +
                '<i class="fas fa-shield-alt"></i> {{Complete the verification challenge below to continue:}}' +
                '</div>' +
                '<div id="geelyconnect_gt_container" style="margin-top:6px;min-height:60px;">' +
                '<i class="fas fa-spinner fa-spin"></i> {{Loading verification widget...}}' +
                '</div>'
            );
            $.getScript('https://static.geetest.com/static/js/gt.js')
                .done(function () {
                    if (typeof initGeetest !== 'function') {
                        $('#geelyconnect_gt_container').html(
                            '<span class="label label-danger">{{GeeTest v3 library loaded but initGeetest not found.}}</span>'
                        );
                        return;
                    }
                    initGeetest({
                        gt: captcha.gt,
                        challenge: captcha.challenge,
                        offline: !!captcha.offline,
                        new_captcha: !!captcha.new_captcha,
                        product: 'popup'
                    }, function (captchaObj) {
                        $('#geelyconnect_gt_container').empty();
                        captchaObj.appendTo('#geelyconnect_gt_container');
                        captchaObj.onSuccess(function () {
                            sendOtpRequest(captchaObj.getValidate());
                        });
                    });
                })
                .fail(function () {
                    $('#geelyconnect_gt_container').html(
                        '<div class="alert alert-danger" style="margin-top:6px;">' +
                        '<i class="fas fa-exclamation-triangle"></i> ' +
                        '{{Could not load GeeTest v3 widget.}}' +
                        '</div>'
                    );
                });
        }
    }

    $('#bt_geelyconnect_request_otp').off('click').on('click', function () {
        var $btn = $(this);
        var email = $('#geelyconnect_username_input').val();
        if (!email || email.indexOf('@') < 1) {
            $('#div_alert').showAlert({message: '{{Please enter a valid email address first.}}', level: 'warning'});
            return;
        }
        $btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> {{Initializing...}}');
        $.ajax({
            type: 'POST',
            url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
            data: {
                action: 'authStart',
                email: email,
                country_code: $('#geelyconnect_country_input').val()
            },
            dataType: 'json',
            error: function (request, status, error) {
                $btn.prop('disabled', false).html('<i class="fas fa-envelope"></i> {{Start Login & Send 6-Digit OTP}}');
                handleAjaxError(request, status, error);
            },
            success: function (data) {
                $btn.prop('disabled', false).html('<i class="fas fa-envelope"></i> {{Start Login & Send 6-Digit OTP}}');
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                renderInteractiveCaptcha((data.result && data.result.captcha) ? data.result.captcha : {type: 'none'});
            }
        });
    });

    $('#bt_geelyconnect_provision_mtls').off('click').on('click', function () {
        $.ajax({
            type: 'POST',
            url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
            data: {action: 'provisionMtls'},
            dataType: 'json',
            error: function (request, status, error) {
                handleAjaxError(request, status, error);
            },
            success: function (data) {
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                $('#div_alert').showAlert({message: '{{mTLS client certificate generated and provisioned!}}', level: 'success'});
            }
        });
    });

    $('#bt_geelyconnect_load_endpoints').off('click').on('click', function () {
        $.ajax({
            type: 'POST',
            url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
            data: {action: 'getEndpointOverrides'},
            dataType: 'json',
            success: function (data) {
                if (data.state === 'ok') {
                    $('#geelyconnect_endpoints_json').val(data.result.json || '');
                }
            }
        });
    });

    $('#bt_geelyconnect_save_endpoints').off('click').on('click', function () {
        $.ajax({
            type: 'POST',
            url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
            data: {
                action: 'saveEndpointOverrides',
                json: $('#geelyconnect_endpoints_json').val()
            },
            dataType: 'json',
            error: function (request, status, error) {
                handleAjaxError(request, status, error);
            },
            success: function (data) {
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                $('#div_alert').showAlert({message: '{{Endpoint overrides saved and applied.}}', level: 'success'});
            }
        });
    });

    $('#bt_geelyconnect_verify_otp').off('click').on('click', function () {
        $.ajax({
            type: 'POST',
            url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
            data: {
                action: 'verifyOtp',
                email: $('#geelyconnect_username_input').val(),
                country_code: $('#geelyconnect_country_input').val(),
                otp_code: $('#geelyconnect_otp_input').val()
            },
            dataType: 'json',
            error: function (request, status, error) {
                handleAjaxError(request, status, error);
            },
            success: function (data) {
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                $('#geelyconnect_otp_input').val('');
                $('#div_alert').showAlert({message: '{{OTP verified and mTLS certificate provisioned!}}', level: 'success'});
            }
        });
    });

    $('#bt_geelyconnect_check_deps').off('click').on('click', function () {
        $.ajax({
            type: 'POST',
            url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
            data: {action: 'checkDependencyUpdates'},
            dataType: 'json',
            error: function (request, status, error) {
                handleAjaxError(request, status, error);
            },
            success: function (data) {
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                var count = (data.result && data.result.updates) ? data.result.updates.length : 0;
                var msg = count > 0
                    ? '{{Dependency updates found:}} ' + count + ' ({{Details sent to your private notifications / Message Center}})'
                    : '{{All dependencies are up to date.}}';
                $('#div_alert').showAlert({message: msg, level: count > 0 ? 'warning' : 'success'});
            }
        });
    });

    $('#bt_geelyconnect_clear_pin').off('click').on('click', function () {
        $.ajax({
            type: 'POST',
            url: 'plugins/geelyconnect/core/ajax/geelyconnect.ajax.php',
            data: {
                action: 'clearUnlockPin'
            },
            dataType: 'json',
            error: function (request, status, error) {
                handleAjaxError(request, status, error);
            },
            success: function (data) {
                if (data.state !== 'ok') {
                    $('#div_alert').showAlert({message: data.result, level: 'danger'});
                    return;
                }
                document.getElementById('geelyconnect_pin_input').value = '';
                document.getElementById('geelyconnect_pin_input').placeholder = '{{Optional 4-8 digit PIN}}';
                $('#div_alert').showAlert({message: '{{Unlock PIN cleared.}}', level: 'success'});
            }
        });
    });
</script>
