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
    cancelled_upload = ability("wp-ai-bridge/file-handoff-cancel", {"handoff_id": up["handoff_id"]})
    assert cancelled_upload["state"] == "verified" and cancelled_upload["link_revoked"] and cancelled_upload["transfer_id"] == lease
    assert status(up)["sha256"] == digest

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
    assert ability("wp-ai-bridge/file-handoff-cancel", {"handoff_id": down["handoff_id"]})["state"] == "download_dispatched"
    # Completed links do not consume concurrent capacity; retain the receipts.
    capacity = ability("wp-ai-bridge/private-transfer", {"action": "limits"})["max_sessions"]
    for _ in range(capacity + 1):
        completed = ability("wp-ai-bridge/file-handoff-create", {"direction": "download", "transfer_id": lease})
        code, data, _ = post(completed, nonce(completed))
        assert code == 200 and data == payload and status(completed)["state"] == "download_dispatched"
    assert status(down)["state"] == "download_dispatched" and status(up)["state"] == "verified"
    ready = [ability("wp-ai-bridge/file-handoff-create", {"direction": "download", "transfer_id": lease}) for _ in range(capacity)]
    ability("wp-ai-bridge/file-handoff-create", {"direction": "download", "transfer_id": lease}, expect_success=False)
    for link in ready:
        assert ability("wp-ai-bridge/file-handoff-cancel", {"handoff_id": link["handoff_id"]})["state"] == "cancelled"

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
    # Fill the actual private-byte reservation capacity, not just link capacity.
    reservations = [ability("wp-ai-bridge/private-transfer", {"action": "begin", "purpose": "media", "total_bytes": 1, "sha256": hashlib.sha256(b"a").hexdigest()})["transfer_id"] for _ in range(capacity - 1)]
    try:
        refused = ability("wp-ai-bridge/file-handoff-create", {"direction": "upload", "purpose": "media"})
        assert post(refused, nonce(refused), payload)[0] == 409
        rejected = status(refused)
        assert rejected["state"] == "upload_not_allocated" and rejected["allocation_error"] == "transfer_capacity" and len(rejected["transfer_id"]) == 64
        ability("wp-ai-bridge/private-transfer", {"action": "status", "transfer_id": rejected["transfer_id"]}, expect_success=False)
        assert ability("wp-ai-bridge/file-handoff-cancel", {"handoff_id": refused["handoff_id"]})["state"] == "upload_not_allocated"
    finally:
        for reservation in reservations:
            ability("wp-ai-bridge/private-transfer", {"action": "cancel", "transfer_id": reservation})
    retry = ability("wp-ai-bridge/file-handoff-create", {"direction": "upload", "purpose": "media", "expected_sha256": digest})
    assert post(retry, nonce(retry), payload)[0] == 200 and status(retry)["sha256"] == digest
    ability("wp-ai-bridge/private-transfer", {"action": "cancel", "transfer_id": status(retry)["transfer_id"]})
    ability("wp-ai-bridge/private-transfer", {"action": "cancel", "transfer_id": lease})
    print("PASS: #225 native browser login, explicit confirmation, multipart upload, exact private lease, byte-exact download, nonce/invalid digest/anonymous/replay/cancel/expiry denials, terminal receipt retention, concurrent admission capacity, confirmed allocation rejection and reuse after capacity reclamation.")
