# -*- coding: utf-8 -*-
"""Geely Global / ECARX cloud API client for Jeedom Geely Connect.

Protocol adapted from nitaybz/geely-global-ha (MIT License):
- 7-field HMAC-SHA1 ECARX signer (X-signature, X-api-signature-nonce, X-timestamp).
- cidpsso interactive GeeTest login (human-solved in browser; never automated) ->
  cidpcar vehicle list -> EC P-256 CSR mTLS provisioning (/auth/cert/info + /file) ->
  getCode + /auth/account/session/secure JWT exchange.
- Strict TLS verification (verify=True or pinned data/certs/ca.crt).
"""

import base64
import copy
import hashlib
import hmac
import json
import logging
import os
import random
import secrets
import ssl
import string
import subprocess
import tempfile
import time
import uuid
from urllib.parse import parse_qsl, quote, urlparse

import requests
from requests.adapters import HTTPAdapter

ALLOWED_HOST_SUFFIXES = ('.geely.com', '.ecloudeu.com', '.ecloudus.com', '.ecloudkr.com', '.xcloudsvc.com')
CAPTCHA_V4_KEYS = ('lot_number', 'captcha_output', 'pass_token', 'gen_time', 'captcha_id')
AUTH_FAILURE_CODES = {60000000, 60000001, 60000110, '60000000', '60000001', '60000110', 1402, '1402'}
DEFAULT_ENDPOINTS_FILE = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'endpoints.json')
CLIENT_ID = 'OOGLE0000APPE64ARM64264T31485278'


class GeelyApiError(Exception):
    """Raised when Geely cloud authentication or API communication fails."""


class SessionInvalidated(GeelyApiError):
    """Raised when the cidpsso token is missing, expired, or revoked by another client."""


class _TlsAdapter(HTTPAdapter):
    """HTTPAdapter enforcing strict TLS (optional pinned CA + legacy server renegotiation)."""

    def __init__(self, ca_bundle_path=None, **kwargs):
        self.ca_bundle_path = ca_bundle_path
        super().__init__(**kwargs)

    def init_poolmanager(self, *args, **kwargs):
        try:
            import certifi
            base_ca = certifi.where()
        except ImportError:
            base_ca = None
        ctx = ssl.create_default_context(cafile=base_ca)
        ctx.verify_mode = ssl.CERT_REQUIRED
        ctx.check_hostname = True
        ctx.options |= getattr(ssl, 'OP_LEGACY_SERVER_CONNECT', 0x4)
        if self.ca_bundle_path:
            # Add pinned server CA alongside system/certifi CAs so both ECARX
            # private/partial chains (apis.ecloudeu.com) and public Geely CAs
            # (access-app-global.geely.com, m-lcmsam-eu.geely.com, api.ecloudeu.com) verify.
            ctx.load_verify_locations(cafile=self.ca_bundle_path)
            ctx.verify_flags |= getattr(ssl, 'VERIFY_X509_PARTIAL_CHAIN', 0x80000)
        kwargs['ssl_context'] = ctx
        return super().init_poolmanager(*args, **kwargs)


def _deep_merge(base, override):
    result = copy.deepcopy(base)
    for key, value in (override or {}).items():
        if isinstance(value, dict) and isinstance(result.get(key), dict):
            result[key] = _deep_merge(result[key], value)
        else:
            result[key] = value
    return result


def _walk(data, *path, default=None):
    cur = data
    for key in path:
        if not isinstance(cur, dict):
            return default
        cur = cur.get(key)
        if cur is None:
            return default
    return cur


def _write_secret(path, content):
    directory = os.path.dirname(path)
    os.makedirs(directory, mode=0o700, exist_ok=True)
    fd, tmp_path = tempfile.mkstemp(dir=directory)
    try:
        with os.fdopen(fd, 'w', encoding='utf-8') as handle:
            handle.write(content)
        os.chmod(tmp_path, 0o600)
        os.replace(tmp_path, path)
    finally:
        if os.path.exists(tmp_path):
            os.remove(tmp_path)


def _percent_encode_value(value):
    enc = quote(str(value), safe="!*'();@&=+$?#[]")
    return enc.replace('/', '%2F').replace(':', '%3A').replace(',', '%2C')


def _make_nonce():
    a = ''.join(random.choices('0123456789abcdef', k=3))
    b = ''.join(random.choices('0123456789abcdef', k=12))
    c = ''.join(random.choices(string.ascii_uppercase + string.digits, k=7))
    return f'{a}-{b}{c}{int(time.time() * 1000)}'


def _decode_coord(raw, max_abs):
    if raw in (None, ''):
        return None
    try:
        val = float(raw)
    except (TypeError, ValueError):
        return None
    for divisor in (3_600_000.0, 1e6, 1.0):
        candidate = val / divisor
        if abs(candidate) <= max_abs:
            return round(candidate, 6)
    return None


class GeelyApiClient:
    """Client for Geely Global / ECARX authentication, mTLS provisioning, and telematics."""

    MAX_BACKOFF_SECONDS = 1800

    def __init__(self, username='', password='', region='EU', country_code='ES', cert_dir=''):
        self.username = username
        self.password = password
        self.region = (region or 'EU').upper()
        self.country_code = (country_code or 'ES').upper()
        self.cert_dir = cert_dir
        self.data_dir = os.path.dirname(cert_dir) if cert_dir else ''

        self.endpoints = {}
        self.region_cfg = {}
        self.session = requests.Session()

        self._cidpsso_token = None
        self._user_id = None
        self._jwt = None
        self._jwt_uid = None
        self._jwt_exp = 0.0
        self._refresh_token = None
        self._device_id = None
        self._idfa = None
        self._idfv = None
        self._vehicle_meta = {}
        self._mtls_cert = None
        self._consecutive_failures = 0
        self._next_retry_at = 0.0

        self.reload_endpoints()
        self._load_session()

    def reload_endpoints(self):
        with open(DEFAULT_ENDPOINTS_FILE, 'r', encoding='utf-8') as handle:
            endpoints = json.load(handle)

        override_path = os.path.join(self.data_dir, 'endpoints.json') if self.data_dir else ''
        if override_path and os.path.exists(override_path):
            try:
                with open(override_path, 'r', encoding='utf-8') as handle:
                    endpoints = _deep_merge(endpoints, json.load(handle))
            except (OSError, ValueError) as exc:
                logging.error('Ignoring invalid endpoint override file: %s', exc)

        regions = endpoints.get('regions', {})
        cfg = regions.get(self.region) or regions['EU']
        for host_key in ('cert_host', 'control_host', 'app_host'):
            self._assert_allowed_host(cfg.get(host_key, ''), host_key)

        self.endpoints = endpoints
        self.region_cfg = cfg
        self._mtls_cert = self._resolve_mtls_pair()
        self._build_http_session()

    @staticmethod
    def _assert_allowed_host(host, label):
        h = (host or '').lower()
        if not h or not any(h.endswith(sfx) or h == sfx.lstrip('.') for sfx in ALLOWED_HOST_SUFFIXES):
            raise GeelyApiError(f'Host {label} ("{h}") is not in the Geely allowlist.')

    def _build_http_session(self):
        self.session.close()
        self.session = requests.Session()
        ca_bundle = os.path.join(self.cert_dir, 'ca.crt') if self.cert_dir else ''
        self.session.mount('https://', _TlsAdapter(ca_bundle if (ca_bundle and os.path.exists(ca_bundle)) else None))

    def _resolve_mtls_pair(self):
        if not self.cert_dir:
            return None
        cert_path = os.path.join(self.cert_dir, 'client.crt')
        key_path = os.path.join(self.cert_dir, 'client.key')
        return (cert_path, key_path) if (os.path.exists(cert_path) and os.path.exists(key_path)) else None

    def update_credentials(self, username, password, region='EU', country_code='ES'):
        self.username = username
        self.password = password
        self.region = (region or 'EU').upper()
        self.country_code = (country_code or 'ES').upper()
        self.reload_endpoints()
        self._consecutive_failures = 0
        self._next_retry_at = 0.0

    @staticmethod
    def mask_vin(vin):
        if not vin or len(vin) < 8:
            return '***'
        return f'{vin[:4]}*********{vin[-4:]}'

    # ---------------------------------------------------------------- session

    def _session_path(self):
        return os.path.join(self.cert_dir, 'session.json') if self.cert_dir else ''

    def _load_session(self):
        path = self._session_path()
        if path and os.path.exists(path):
            try:
                with open(path, 'r', encoding='utf-8') as handle:
                    d = json.load(handle)
                self._cidpsso_token = d.get('cidpsso_token') or d.get('access_token') or None
                self._user_id = d.get('user_id') or None
                self._jwt = d.get('jwt') or None
                self._jwt_exp = float(d.get('jwt_exp', 0.0))
                self._refresh_token = d.get('refresh_token') or None
                self._device_id = d.get('device_id') or None
                self._idfa = d.get('idfa') or None
                self._idfv = d.get('idfv') or None
                self._vehicle_meta = d.get('vehicle_meta') or {}
            except (OSError, ValueError):
                logging.warning('Session file unreadable; a new login will be required.')
        changed = False
        for attr, gen in (('_device_id', lambda: uuid.uuid4().hex),
                          ('_idfa', lambda: str(uuid.uuid4()).upper()),
                          ('_idfv', lambda: str(uuid.uuid4()).upper())):
            if not getattr(self, attr):
                setattr(self, attr, gen())
                changed = True
        if changed:
            self._save_session()

    def _save_session(self):
        path = self._session_path()
        if not path:
            return
        _write_secret(path, json.dumps({
            'cidpsso_token': self._cidpsso_token,
            'access_token': self._cidpsso_token,
            'user_id': self._user_id,
            'jwt': self._jwt,
            'jwt_exp': self._jwt_exp,
            'refresh_token': self._refresh_token,
            'device_id': self._device_id,
            'idfa': self._idfa,
            'idfv': self._idfv,
            'vehicle_meta': self._vehicle_meta,
        }))

    def _clear_session_tokens(self):
        self._cidpsso_token = None
        self._jwt = None
        self._jwt_exp = 0.0
        self._save_session()

    def auth_status(self):
        return {
            'has_session': bool(self._cidpsso_token),
            'token_valid': bool(self._jwt and time.time() < self._jwt_exp),
            'mtls_provisioned': bool(self._mtls_cert),
            'ca_pinned': bool(self.cert_dir and os.path.exists(os.path.join(self.cert_dir, 'ca.crt'))),
            'base_url': f"https://{self.region_cfg['control_host']}",
        }

    # --------------------------------------------------------------- signers

    def _sign_ecarx_headers(self, method, url, body_bytes):
        """7-field HMAC-SHA1 ECARX signer matching Geely Global mobile app."""
        app_id = self.region_cfg.get('app_id', '')
        app_secret = self.region_cfg.get('app_secret', '')
        if not app_id or not app_secret:
            raise GeelyApiError(f'Missing app_id/app_secret for region {self.region}.')

        parsed = urlparse(url)
        nonce = _make_nonce()
        ts_ms = int(time.time() * 1000)
        accept = 'application/json;responseformat=3'
        canonical_headers = f'x-api-signature-nonce:{nonce}\nx-api-signature-version:1.0\n'
        qis = sorted(parse_qsl(parsed.query, keep_blank_values=True), key=lambda kv: kv[0])
        canonical_query = '&'.join(f'{k}={_percent_encode_value(v)}' for k, v in qis)
        md5_b64 = base64.b64encode(hashlib.md5(body_bytes).digest()).decode()
        sign_str = '\n'.join([accept, canonical_headers, canonical_query, md5_b64, str(ts_ms), method.upper(), parsed.path])
        sig = base64.b64encode(hmac.new(app_secret.encode(), sign_str.encode(), hashlib.sha1).digest()).decode()

        return {
            'X-APP-ID': app_id,
            'Accept': accept,
            'X-AGENT-TYPE': 'android',
            'X-DEVICE-TYPE': 'mobile',
            'X-OPERATOR-CODE': 'geely',
            'X-DEVICE-IDENTIFIER': self._device_id,
            'X-ENV-TYPE': 'production',
            'X-VERSION': 'geelyNew',
            'X-TIMEZONE': 'UTC',
            'Accept-Language': 'en_US',
            'Content-Type': 'application/json; charset=utf-8',
            'X-api-signature-version': '1.0',
            'X-api-signature-nonce': nonce,
            'X-timestamp': str(ts_ms),
            'X-signature': sig,
            'user-agent': 'okhttp/4.11.0',
        }

    def _cidp_headers(self, include_token=False):
        rt = int(time.time() * 1000)
        headers = {
            'Content-Type': 'application/json',
            'User-Agent': 'geely/1.9.8 (iPhone; iOS 26.3.1; Scale/3.00)',
            'version': '1.9.8',
            'devicename': 'Jeedom',
            'model': 'iPhone',
            'system-flag': '1',
            'systemversion': '26.3.1',
            'countrycode': self.country_code,
            'accept-language': 'en-GB',
            'lang': 'en-GB',
            'accept': '*/*',
            'devicehardwareidfa': self._idfa,
            'devicehardwareidfv': self._idfv,
            'requesttime': str(rt),
            'requestid': f'{rt}{secrets.token_hex(6)}',
        }
        if include_token and self._cidpsso_token:
            headers['token'] = self._cidpsso_token
        if include_token and self._user_id:
            headers['userid'] = str(self._user_id)
        return headers

    def _ecarx_request(self, host, method, path, body_dict=None, use_mtls=True, extra_headers=None):
        body_bytes = json.dumps(body_dict, separators=(',', ':')).encode('utf-8') if body_dict is not None else b''
        url = f'https://{host}{path}'
        headers = self._sign_ecarx_headers(method, url, body_bytes)
        if extra_headers:
            headers.update(extra_headers)
        try:
            resp = self.session.request(
                method=method, url=url, data=body_bytes if body_bytes else None,
                headers=headers, cert=(self._mtls_cert if use_mtls else None),
                timeout=25, verify=True,
            )
            return resp.json()
        except requests.RequestException as exc:
            raise GeelyApiError(f'Geely API request error on {path}: {exc}') from exc
        except ValueError as exc:
            raise GeelyApiError(f'Invalid JSON response on {path}') from exc

    # ----------------------------------------------------------- auth flow

    def _record_auth_failure(self):
        self._consecutive_failures += 1
        delay = min(self.MAX_BACKOFF_SECONDS, 15 * (2 ** (self._consecutive_failures - 1)))
        self._next_retry_at = time.time() + delay
        logging.warning('Authentication failure #%d; backing off for %d seconds.', self._consecutive_failures, delay)

    def _check_backoff(self):
        remaining = int(self._next_retry_at - time.time())
        if remaining > 0:
            raise GeelyApiError(f'Authentication rate-limited; retry in {remaining}s.')

    def auth_start(self, email, country_code='ES'):
        """Return interactive GeeTest v4 challenge descriptor for the human admin to solve."""
        self._check_backoff()
        self.country_code = (country_code or self.country_code).upper()
        # Geely's /cidpsso/captcha/v3/getCaptcha expects a GeeTest v4 captcha solved on
        # Geely's self-hosted GeeTest server (captcha4.geely.com).
        captcha_id = str(self.endpoints.get('captcha_id') or '4c1ef89633cbab987d1ee170115a8dd4')
        api_server = str(self.endpoints.get('captcha_host') or 'captcha4.geely.com')
        self._assert_allowed_host(api_server, 'captcha_host')
        return {
            'captcha': {
                'type': 'geetest_v4',
                'captcha_id': captcha_id,
                'api_server': api_server,
            }
        }

    def request_otp(self, email, country_code='ES', captcha=None):
        """Send 6-digit email OTP using the human-solved GeeTest v4 result."""
        if not email:
            raise GeelyApiError('Email is required.')
        self._check_backoff()
        self.country_code = (country_code or self.country_code).upper()
        c = captcha if isinstance(captcha, dict) else {}
        if not all(c.get(k) for k in ('lot_number', 'captcha_output', 'pass_token', 'gen_time')):
            raise GeelyApiError('Human verification challenge must be completed first.')

        login_host = self.endpoints['login_host']
        path = self.endpoints['auth']['get_captcha']
        body = {
            'captchaType': '2',
            'passToken': str(c['pass_token']),
            'platform': 'ios-login',
            'lotNumber': str(c['lot_number']),
            'captchaOutput': str(c['captcha_output']),
            'genTime': str(c['gen_time']),
            'email': email,
            'captchaScene': '101',
        }
        try:
            r = self.session.post(f'{login_host}{path}', headers=self._cidp_headers(), json=body, timeout=20, verify=True)
            data = r.json()
        except (requests.RequestException, ValueError) as exc:
            self._record_auth_failure()
            raise GeelyApiError(f'OTP request failed: {exc}') from exc

        if not (data.get('success') or data.get('code') == 10000000):
            self._record_auth_failure()
            raise GeelyApiError(f"Geely rejected OTP request: {data.get('message') or data.get('code')}")
        self._consecutive_failures = 0
        self._next_retry_at = 0.0
        return {'otp_sent': True}

    def verify_otp_and_provision_mtls(self, email, otp_code, country_code='ES'):
        """Verify 6-digit OTP -> cidpsso token -> discover region -> provision EC P-256 mTLS cert."""
        if not email or not otp_code:
            raise GeelyApiError('Email and 6-digit OTP code are required.')
        self._check_backoff()
        self.country_code = (country_code or self.country_code).upper()

        login_host = self.endpoints['login_host']
        path = self.endpoints['auth']['login']
        body = {
            'countryCode': self.country_code,
            'account': email,
            'code': str(otp_code).strip(),
            'registerSource': 102,
            'loginType': 3,
            'accountType': 2,
        }
        try:
            r = self.session.post(f'{login_host}{path}', headers=self._cidp_headers(), json=body, timeout=20, verify=True)
            resp = r.json()
        except (requests.RequestException, ValueError) as exc:
            self._record_auth_failure()
            raise GeelyApiError(f'OTP verification failed: {exc}') from exc

        if resp.get('code') != 10000000:
            self._record_auth_failure()
            raise GeelyApiError(f"Invalid OTP or login rejected: {resp.get('message') or resp.get('code')}")

        data = resp.get('data') or {}
        self._cidpsso_token = data.get('token')
        self._user_id = str(data.get('userId') or data.get('id') or '')
        if not self._cidpsso_token or not self._user_id:
            raise GeelyApiError('Login response missing token or userId.')

        # Derive telematics region from login response (tspInfo[].serviceRegion / edgeInfo.code).
        derived_region = self._derive_region(data)
        if derived_region in self.endpoints.get('regions', {}):
            self.region = derived_region
            self.reload_endpoints()

        self._consecutive_failures = 0
        self._next_retry_at = 0.0
        self._save_session()

        provisioned = bool(self._mtls_cert)
        if not provisioned:
            provisioned = self.provision_mtls()['mtls_provisioned']
        return {'verified': True, 'mtls_provisioned': provisioned, 'region': self.region}

    def _derive_region(self, login_data):
        for entry in (login_data.get('tspInfo') or []):
            if entry.get('serviceRegion'):
                return str(entry['serviceRegion']).upper()
        edge = login_data.get('edgeInfo') or {}
        return str(edge.get('code') or self.region).upper()

    def _generate_ec_csr(self, key_path, csr_path):
        """Generate EC P-256 private key and CSR locally via openssl CLI (0600, private key stays local)."""
        if not self._user_id:
            raise GeelyApiError('User ID is required to generate mTLS CSR.')
        cn_short = hashlib.sha256(str(self._user_id).encode()).hexdigest()[:8]
        subj = f'/C=CN/ST=ZheJiang/L=Hangzhou/O=ECARX/OU=CloudDept/CN={cn_short}'
        cmd = ['openssl', 'req', '-new', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1',
               '-nodes', '-keyout', key_path, '-out', csr_path, '-subj', subj]
        old_umask = os.umask(0o077)
        try:
            subprocess.run(cmd, check=True, timeout=60, capture_output=True)
        except (OSError, subprocess.SubprocessError) as exc:
            raise GeelyApiError(f'Local EC P-256 CSR generation failed: {exc}') from exc
        finally:
            os.umask(old_umask)
        os.chmod(key_path, 0o600)

    def provision_mtls(self):
        """Provision per-device mTLS client certificate via /auth/cert/info + /auth/cert/file."""
        if not self.cert_dir or not self._cidpsso_token or not self._user_id:
            raise GeelyApiError('Active cidpsso session is required before provisioning mTLS.')
        os.makedirs(self.cert_dir, mode=0o700, exist_ok=True)
        key_tmp = os.path.join(self.cert_dir, 'client.key.pending')
        csr_tmp = os.path.join(self.cert_dir, 'client.csr.pending')
        cert_host = self.region_cfg['cert_host']

        try:
            self._generate_ec_csr(key_tmp, csr_tmp)
            with open(csr_tmp, 'r', encoding='utf-8') as handle:
                csr_pem = handle.read()

            info_resp = self._ecarx_request(
                cert_host, 'POST', self.endpoints['auth']['cert_info'],
                {'checkValue': str(self._user_id)}, use_mtls=False,
            )
            if info_resp.get('code') != 1000:
                raise GeelyApiError(f"cert/info failed: {info_resp.get('message') or info_resp.get('code')}")
            check_code = info_resp['data']['checkCode']

            device_for_cert = hashlib.sha256(f'{self._user_id}_jeedom'.encode()).hexdigest()
            file_resp = self._ecarx_request(
                cert_host, 'POST', self.endpoints['auth']['cert_file'],
                {
                    'csr': csr_pem,
                    'identityType': 'geelyos',
                    'accessToken': self._cidpsso_token,
                    'deviceId': device_for_cert,
                    'checkCode': check_code,
                },
                use_mtls=False,
            )
            if file_resp.get('code') != 1000:
                raise GeelyApiError(f"cert/file failed: {file_resp.get('message') or file_resp.get('code')}")

            cert_pem = file_resp['data']['cert']
            _write_secret(os.path.join(self.cert_dir, 'client.crt'), str(cert_pem).strip() + '\n')
            os.replace(key_tmp, os.path.join(self.cert_dir, 'client.key'))
            self._mtls_cert = self._resolve_mtls_pair()
            logging.info('mTLS EC P-256 client certificate provisioned securely.')
            return {'mtls_provisioned': True}
        finally:
            for p in (key_tmp, csr_tmp):
                if os.path.exists(p):
                    os.remove(p)

    # -------------------------------------------------------- JWT lifecycle

    def _get_access_code(self):
        if not self._cidpsso_token:
            raise SessionInvalidated('No active Geely session. Complete email OTP login in configuration.')
        app_host = self.region_cfg['app_host']
        path = self.endpoints['auth']['get_code']
        try:
            r = self.session.post(
                f'https://{app_host}{path}', headers=self._cidp_headers(include_token=True),
                json={'state': str(uuid.uuid4())}, timeout=15, verify=True,
            )
            j = r.json()
        except (requests.RequestException, ValueError) as exc:
            raise GeelyApiError(f'getCode failed: {exc}') from exc
        if j.get('code') in AUTH_FAILURE_CODES:
            self._clear_session_tokens()
            raise SessionInvalidated('Geely cidpsso token revoked (logged in elsewhere or expired).')
        if j.get('code') != 10000000:
            raise GeelyApiError(f"getCode failed: {j.get('message') or j.get('code')}")
        return j['data']['accessCode']

    def _refresh_jwt(self):
        ac = self._get_access_code()
        j = self._ecarx_request(
            self.region_cfg['control_host'], 'POST', self.endpoints['auth']['session_secure'],
            {'authCode': ac}, use_mtls=True,
        )
        if j.get('code') in AUTH_FAILURE_CODES:
            self._clear_session_tokens()
            raise SessionInvalidated('Geely session/secure rejected authentication.')
        if j.get('code') not in (1000, '1000'):
            raise GeelyApiError(f"session/secure failed: {j.get('message') or j.get('code')}")
        d = j['data']
        self._jwt = d['accessToken']
        self._jwt_uid = str(d.get('userId') or self._user_id or '')
        self._jwt_exp = time.time() + int(d.get('expiresIn', 7200))
        self._refresh_token = d.get('refreshToken') or self._refresh_token
        self._save_session()

    def _ensure_jwt(self):
        if not self._mtls_cert:
            raise SessionInvalidated('mTLS client certificate missing. Complete OTP login or provision mTLS.')
        if not self._jwt or time.time() > (self._jwt_exp - 60):
            self._refresh_jwt()
        return self._jwt

    def _control_headers(self, vin):
        meta = self._vehicle_meta.get(vin, {})
        series = meta.get('series') or 'E245-J1'
        return {
            'Authorization': self._ensure_jwt(),
            'X-CLIENT-ID': CLIENT_ID,
            'X-VEHICLE-SERIES': series,
            'X-VEHICLE-MODEL': series,
            'X-Vehicle-IDENTIFIER': vin,
        }

    def _authed_control_call(self, vin, method, path, body_dict=None):
        host = self.region_cfg['control_host']
        j = self._ecarx_request(host, method, path, body_dict, use_mtls=True, extra_headers=self._control_headers(vin))
        if j.get('code') in (1402, '1402'):
            self._jwt = None
            self._jwt_exp = 0.0
            self._refresh_jwt()
            j = self._ecarx_request(host, method, path, body_dict, use_mtls=True, extra_headers=self._control_headers(vin))
        if j.get('code') in AUTH_FAILURE_CODES:
            self._clear_session_tokens()
            raise SessionInvalidated(f'Geely control call rejected ({j.get("code")}).')
        return j

    # ----------------------------------------------------------- data APIs

    def get_vehicles(self):
        if not self._cidpsso_token:
            raise SessionInvalidated('No active Geely session.')
        app_host = self.region_cfg['app_host']
        path = self.endpoints['auth']['control_cars']
        try:
            r = self.session.get(
                f'https://{app_host}{path}', headers=self._cidp_headers(include_token=True),
                timeout=20, verify=True,
            )
            j = r.json()
        except (requests.RequestException, ValueError) as exc:
            raise GeelyApiError(f'controlCars failed: {exc}') from exc
        if j.get('code') in AUTH_FAILURE_CODES:
            self._clear_session_tokens()
            raise SessionInvalidated('Geely cidpsso token revoked.')
        cars = j.get('data') or []
        for car in cars:
            vin = str(car.get('vin', '')).upper()
            if vin:
                self._vehicle_meta[vin] = {
                    'series': car.get('series') or car.get('seriesName') or car.get('modelCode') or 'E245-J1',
                    'model': car.get('modelName') or car.get('seriesName') or car.get('model') or car.get('nickname') or 'Geely',
                    'power_type': car.get('powerType') or 'EV',
                }
        self._save_session()
        return cars

    def get_vehicle_capabilities(self, vin):
        path = self.endpoints['vehicle']['capability'].format(vin=vin)
        j = self._authed_control_call(vin, 'GET', path)
        items = _walk(j, 'data', 'list', default=[])
        meta = self._vehicle_meta.get(vin, {})
        return {'powertrain': str(meta.get('power_type') or 'EV').upper(), 'features': items}

    def get_vehicle_status(self, vin):
        uid = self._jwt_uid or self._user_id or ''
        path = self.endpoints['vehicle']['status'].format(vin=vin, user_id=uid)
        resp = self._authed_control_call(vin, 'GET', path)
        d = resp.get('data') if isinstance(resp.get('data'), dict) else {}

        basic = _walk(d, 'vehicleStatus', 'basicVehicleStatus', default={})
        add = _walk(d, 'vehicleStatus', 'additionalVehicleStatus', default={})
        ev = add.get('electricVehicleStatus') or {}
        maint = add.get('maintenanceStatus') or {}
        clim = add.get('climateStatus') or {}
        safe = add.get('drivingSafetyStatus') or {}
        pos = basic.get('position') or {}
        bat12 = maint.get('mainBatteryStatus') or {}

        lat = _decode_coord(pos.get('latitude'), 90.0)
        lon = _decode_coord(pos.get('longitude'), 180.0)
        conn = str(ev.get('statusOfChargerConnection', '0'))
        charging_map = {'0': 'idle', '1': 'plugged_in', '2': 'plugged_in', '3': 'charging'}

        def is_on(val, truthy=('1', 1, True, 'true')):
            return 1 if val in truthy else 0

        meta = self._vehicle_meta.get(vin, {})
        return {
            'vin': vin,
            'model': meta.get('model', 'Geely'),
            'series': meta.get('series', ''),
            'powertrain': str(meta.get('power_type') or 'EV').upper(),
            'soc': ev.get('chargeLevel', 0),
            'range': ev.get('distanceToEmptyOnBatteryOnly', 0),
            'charging_status': charging_map.get(conn, 'idle'),
            'plug_status': 1 if conn in ('1', '2', '3') else 0,
            'time_to_full_min': ev.get('timeToFullyCharged', 0),
            'lock_status': 1 if str(safe.get('centralLockingStatus', '0')) == '1' else 0,
            'climate_status': is_on(clim.get('preClimateActive')),
            'defrost_status': is_on(clim.get('defrost')),
            'g_clean_status': is_on(clim.get('airBlowerActive')),
            'interior_temp': clim.get('interiorTemp', 0),
            'exterior_temp': clim.get('exteriorTemp', 0),
            'battery_12v': bat12.get('voltage', 12.6),
            'tpms_fl': round(float(maint.get('tyreStatusDriver') or 250) / 100.0, 2),
            'tpms_fr': round(float(maint.get('tyreStatusPassenger') or 250) / 100.0, 2),
            'tpms_rl': round(float(maint.get('tyreStatusDriverRear') or 250) / 100.0, 2),
            'tpms_rr': round(float(maint.get('tyreStatusPassengerRear') or 250) / 100.0, 2),
            'door_fl': is_on(safe.get('doorOpenStatusDriver')),
            'door_fr': is_on(safe.get('doorOpenStatusPassenger')),
            'door_rl': is_on(safe.get('doorOpenStatusDriverRear')),
            'door_rr': is_on(safe.get('doorOpenStatusPassengerRear')),
            'trunk_open': is_on(safe.get('trunkOpenStatus')),
            'hood_open': is_on(safe.get('engineHoodOpenStatus')),
            'sunroof_open': is_on(clim.get('sunroofOpenStatus')),
            'driver_seatbelt': is_on(safe.get('seatBeltStatusDriver'), ('true', True)),
            'service_days': maint.get('daysToService', 0),
            'service_km': maint.get('distanceToService', 0),
            'location': f'{lat},{lon}' if (lat is not None and lon is not None) else '',
            'odometer': maint.get('odometer', 0),
            'last_update': time.strftime('%Y-%m-%d %H:%M:%S'),
        }

    def send_command(self, vin, command, value=None):
        spec = self.endpoints.get('commands', {}).get(command)
        if not spec:
            raise GeelyApiError(f'Unsupported vehicle command: {command}')

        pipe = spec['pipe']
        path = self.endpoints['pipes'][pipe].format(vin=vin)
        logging.info('Dispatching command "%s" for vehicle %s', command, self.mask_vin(vin))

        if pipe == 'telematics':
            params = []
            for p in spec.get('params', []):
                val = str(value) if p['value'] == '{value}' and value is not None else p['value']
                params.append({'key': p['key'], 'value': val})
            body = {
                'command': spec['command'],
                'creator': 'tc',
                'operationScheduling': {
                    'duration': spec.get('duration', 0),
                    'interval': 0,
                    'occurs': 1,
                    'recurrentOperation': False,
                },
                'serviceId': spec['serviceId'],
                'serviceParameters': params,
                'timestamp': str(int(time.time() * 1000)),
                'userId': self._jwt_uid or self._user_id or '',
            }
            resp = self._authed_control_call(vin, 'PUT', path, body)
        else:
            body = copy.deepcopy(spec['body'])
            body['timestamp'] = str(int(time.time() * 1000))
            if body.get('bizType') == '6':
                body['pin'] = vin
                body['vin'] = vin
            resp = self._authed_control_call(vin, 'POST', path, body)

        if resp.get('code') not in (1000, '1000') or resp.get('success') not in (True, 'true'):
            raise GeelyApiError(f"Geely rejected command: {resp.get('message') or resp.get('code')}")
        return resp
