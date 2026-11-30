"""Actual native WordPress cookie session and multipart private file handoff."""
import os
import hashlib
import http.cookiejar
import re
import secrets
import ssl
import time
import urllib.error
import urllib.parse
import urllib.request


def exercise(port, ability, admin_password):
    origin = "https://localhost:%d" % port
    jar = http.cookiejar.CookieJar()
    browser = urllib.request.build_opener(
        urllib.request.HTTPSHandler(context=ssl._create_unverified_context()),
        urllib.request.HTTPCookieProcessor(jar),
    )
    anonymous = urllib.request.build_opener(
        urllib.request.HTTPSHandler(context=ssl._create_unverified_context())
    )

    def request(url, data=None, headers=None, client=browser):
        assert url.startswith(origin + "/"), "Handoff URL escaped disposable fixture"
        req = urllib.request.Request(url, data=data, headers=headers or {})
        try:
            with client.open(req, timeout=30) as reply:
                return reply.status, reply.read(), reply.headers
        except urllib.error.HTTPError as error:
            return error.code, error.read(), error.headers

    login = origin + "/wp-login.php"
    assert request(login)[0] == 200
    fields = urllib.parse.urlencode({
        "log": os.environ.get("WPAI225_DISPOSABLE_BROWSER_USER", "admin"), "pwd": admin_password, "wp-submit": "Log In",
        "redirect_to": origin + "/wp-admin/", "testcookie": "1"
    }).encode()
    code, _, _ = request(login, fields)
    assert code == 200 and any(c.name.startswith("wordpress_logged_in_") for c in jar), "Native login failed"

    def status(handoff):
        return ability("wp-ai-bridge/file-handoff-status", {"handoff_id": handoff["handoff_id"]})

    def nonce(handoff):
        code, page, headers = request(handoff["url"])
        assert code == 200 and "no-store" in headers["Cache-Control"]
        match = re.search(rb'name="_wpnonce"\s+value="([^"]+)"', page)
        assert match, "Native handoff confirmation nonce missing"
        return match.group(1).decode()

    def post(handoff, value, data=None):
        if data is None:
            return request(handoff["url"], urllib.parse.urlencode({"_wpnonce": value}).encode())
        boundary = secrets.token_hex(18)
        body = (
            ("--" + boundary + '\r\nContent-Disposition: form-data; name="_wpnonce"\r\n\r\n' + value +
             "\r\n--" + boundary + '\r\nContent-Disposition: form-data; name="wpai_file"; filename="fixture.bin"\r\nContent-Type: application/octet-stream\r\n\r\n').encode()
            + data + ("\r\n--" + boundary + "--\r\n").encode()
        )
        return request(handoff["url"], body, {"Content-Type": "multipart/form-data; boundary=" + boundary})

    payload = secrets.token_bytes(96 * 1024) + "سلام — WordPress".encode()
    digest = hashlib.sha256(payload).hexdigest()
    up = ability("wp-ai-bridge/file-handoff-create", {
        "direction": "upload", "purpose": "media", "expected_bytes": len(payload),
        "expected_sha256": digest,
    })
    assert up["state"] == "ready" and up["transfer_id"] == ""
    assert request(up["url"], b"_wpnonce=invalid", client=anonymous)[0] == 403
    n = nonce(up)
    assert status(up)["state"] == "ready", "GET unexpectedly claimed a link"
    assert post(up, "invalid", payload)[0] == 403
    invalid = bytes([payload[0] ^ 1]) + payload[1:]
    assert post(up, n, invalid)[0] == 400
    assert status(up)["state"] == "ready", "Invalid upload consumed the grant"
    code, _, _ = post(up, n, payload)
    assert code == 200, "Authorized native multipart upload returned HTTP %d" % code
    verified = status(up)
    assert verified["state"] == "verified" and verified["sha256"] == digest
    lease = verified["transfer_id"]
    assert len(lease) == 64 and verified["total_bytes"] == len(payload)
    receipt = ability("wp-ai-bridge/private-transfer", {"action": "status", "transfer_id": lease})
    assert receipt["state"] == "verified" and receipt["sha256"] == digest and int(receipt["destination_id"]) == 0
    assert post(up, n, payload)[0] == 403, "Repeated browser upload was accepted"

    down = ability("wp-ai-bridge/file-handoff-create", {
        "direction": "download", "transfer_id": lease, "filename": "fixture.bin",
    })
    n = nonce(down)
    code, data, headers = post(down, n)
    assert code == 200 and data == payload, "Native browser download did not match verified bytes"
    assert headers["Content-Type"] == "application/octet-stream" and "attachment" in headers["Content-Disposition"]
    assert int(headers["Content-Length"]) == len(payload)
    assert status(down)["state"] == "download_dispatched"
    assert post(down, n)[0] == 403, "Repeated browser download was accepted"

    revoked = ability("wp-ai-bridge/file-handoff-create", {"direction": "download", "transfer_id": lease})
    n = nonce(revoked)
    ability("wp-ai-bridge/file-handoff-cancel", {"handoff_id": revoked["handoff_id"]})
    assert post(revoked, n)[0] == 403
    expired = ability("wp-ai-bridge/file-handoff-create", {
        "direction": "download", "transfer_id": lease, "ttl_seconds": 1,
    })
    time.sleep(2)
    assert request(expired["url"])[0] == 403
    assert status(expired)["state"] == "expired"
    ability("wp-ai-bridge/private-transfer", {"action": "cancel", "transfer_id": lease})
    print("PASS: #225 native browser login, explicit confirmation, multipart upload, exact private lease, byte-exact download, nonce/invalid digest/anonymous/replay/cancel/expiry denials.")
