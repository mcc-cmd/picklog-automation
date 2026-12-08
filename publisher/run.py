"""PICKLOG publisher — applies the repository's content/ folder to the WordPress site.

Runs as a Render cron job. Every run is idempotent:
  1. plugin self-update (when dist/plugin.json is newer than the site's plugin)
  2. pages        content/pages/*.json (+ .html)  — created/updated immediately
  3. site config  content/site.json               — categories, menus, plugin options, hidden old posts
  4. posts        content/posts/*.json (+ .html)  — updated immediately; NEW posts limited per KST day
  5. prints a compact state snapshot (read back through Render logs)

Environment: WP_URL, WP_USER, WP_APP_PASSWORD, DAILY_POST_LIMIT (default 2), WEEKLY_POST_LIMIT (default 2), DRY_RUN (0/1)
"""
import datetime as dt
import glob
import hashlib
import json
import os
import re
import sys
import time

import requests

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
REPO_TARBALL = os.environ.get("CONTENT_TARBALL", "https://codeload.github.com/mcc-cmd/picklog-automation/tar.gz/refs/heads/main")


def fetch_latest_content():
    """Use the newest content/ and dist/ from GitHub main, so runs never depend on a Render redeploy."""
    global ROOT
    if os.environ.get("CONTENT_SOURCE", "github") != "github":
        return
    import io, tarfile, tempfile
    try:
        r = requests.get(REPO_TARBALL, timeout=60)
        r.raise_for_status()
        tmp = tempfile.mkdtemp(prefix="picklog-")
        with tarfile.open(fileobj=io.BytesIO(r.content), mode="r:gz") as tf:
            members = [m for m in tf.getmembers() if "/content/" in m.name or "/dist/plugin.json" in m.name]
            tf.extractall(tmp, members=members, filter="data")
        top = os.path.join(tmp, os.listdir(tmp)[0])
        if os.path.isdir(os.path.join(top, "content")):
            ROOT = top
            print("content: GitHub main (latest)", flush=True)
    except Exception as e:  # fall back to the deployed copy
        print("content: using deployed copy (", e, ")", flush=True)
WP_URL = os.environ.get("WP_URL", "https://picklog.kr").rstrip("/")
AUTH = (os.environ.get("WP_USER", ""), os.environ.get("WP_APP_PASSWORD", "").replace(" ", ""))
LIMIT = int(os.environ.get("DAILY_POST_LIMIT", "2"))
WEEK_LIMIT = int(os.environ.get("WEEKLY_POST_LIMIT", "2"))  # 2026-12-08: AdSense 3rd rejection (low value) -> max 2 new posts per rolling 7 days
HOURS = os.environ.get("PUBLISH_HOURS", "8-21")  # KST hours in which NEW posts may go out
DRY = os.environ.get("DRY_RUN", "0") == "1"
KST = dt.timezone(dt.timedelta(hours=9))
S = requests.Session()
S.headers.update({"User-Agent": "picklog-publisher/1.0", "Accept": "application/json"})


ERRORS = []
NOTIFY_URL = os.environ.get("HUB_NOTIFY_URL", "https://ai-content-automation-center.onrender.com/api/notify")
NOTIFY_TOKEN = os.environ.get("HUB_NOTIFY_TOKEN", "")
REPORT_HOUR = int(os.environ.get("REPORT_HOUR", "21"))  # KST hour of the daily KakaoTalk summary


def log(*a):
    msg = " ".join(str(x) for x in a)
    if msg.startswith("ERROR"):
        ERRORS.append(msg)
    print(msg, flush=True)


def notify(text, key="", cooldown_hours=6):
    """KakaoTalk '나에게 보내기' via the AI automation center hub (its existing Kakao connection). Never raises."""
    if not NOTIFY_TOKEN:
        return
    try:
        r = requests.post(NOTIFY_URL, json={"text": text[:200], "key": key, "cooldown_hours": cooldown_hours},
                          headers={"X-Notify-Token": NOTIFY_TOKEN}, timeout=120)
        print(f"notify: {r.status_code} {r.text[:160]}", flush=True)
    except requests.RequestException as e:
        print(f"notify failed: {e}", flush=True)


def api(method, route, body=None, retries=3):
    url = f"{WP_URL}/?rest_route=/picklog/v1/{route}"
    for i in range(retries):
        try:
            r = S.request(method, url, json=body, auth=AUTH, timeout=60)
            if r.status_code >= 500 and i < retries - 1:
                time.sleep(3 * (i + 1)); continue
            return r
        except requests.RequestException as e:
            if i == retries - 1: raise
            log("network retry:", e); time.sleep(3 * (i + 1))


def load_items(folder):
    items = []
    for jf in sorted(glob.glob(os.path.join(ROOT, "content", folder, "*.json"))):
        with open(jf, encoding="utf-8") as f:
            meta = json.load(f)
        hf = jf[:-5] + ".html"
        meta["_raw"] = open(hf, encoding="utf-8").read() if os.path.exists(hf) else meta.pop("content", "")
        meta.setdefault("type", "page" if folder == "pages" else "post")
        meta["_file"] = os.path.basename(jf)
        items.append(meta)
    return items


LINK_RE = re.compile(r'<a\s+[^>]*href="/([a-z0-9\-]+)/"[^>]*>(.*?)</a>', re.S)


def resolve(item, live, managed_slugs):
    """Unlink internal links to managed posts that are not published yet (avoids 404s while drip-publishing)."""
    def sub(m):
        slug = m.group(1)
        return m.group(0) if (slug in live or slug not in managed_slugs) else m.group(2)
    item["content"] = LINK_RE.sub(sub, item["_raw"])
    raw = json.dumps({k: v for k, v in item.items() if not k.startswith("_") and k != "hash"}, ensure_ascii=False, sort_keys=True)
    item["hash"] = hashlib.sha256(raw.encode()).hexdigest()[:16]
    return item


def upsert(item):
    body = {k: v for k, v in item.items() if not k.startswith("_") and k not in ("order", "not_before")}
    if DRY:
        log("DRY upsert", item["key"]); return {"id": 0, "action": "dry"}
    r = api("POST", "upsert", body)
    if r.status_code != 200:
        log("ERROR upsert", item["key"], r.status_code, r.text[:300]); return None
    res = r.json()
    log(f"{res['action']:8} {item['type']:4} {item['key']} -> {res['link']}")
    return res


def main():
    fetch_latest_content()
    if not AUTH[0] or not AUTH[1]:
        log("ERROR: WP_USER / WP_APP_PASSWORD are not set in the Render environment."); return 1
    r = api("GET", "state")
    if r.status_code == 404 or (r.status_code == 200 and "plugin" not in r.text):
        log("WAITING: PICKLOG plugin v2.1+ is not active on the site yet (route /picklog/v1/state missing)."); return 0
    if r.status_code in (401, 403):
        try:
            code = r.json().get("code", "")
        except ValueError:
            code = "non-json"
        pw = AUTH[1]
        hint = {
            "incorrect_password": "password rejected — WP_APP_PASSWORD is not the application password of this user",
            "invalid_username": "WP_USER does not exist on the site",
            "rest_forbidden": "credentials not accepted — wrong/revoked application password, or the host strips the Authorization header",
            "rest_not_logged_in": "credentials not accepted — wrong/revoked application password, or the host strips the Authorization header",
        }.get(code, "unknown")
        placeholder = "PASTE" in pw.upper()
        log(f"ERROR: authentication failed (HTTP {r.status_code}, code={code}) — {hint}. "
            f"user={AUTH[0]} password_length={len(pw)} placeholder_still_set={placeholder}")
        return 1
    r.raise_for_status()
    state = r.json()
    owner = f"{os.environ.get('RENDER_INSTANCE_ID', 'local')}-{int(time.time())}"
    lk = api("POST", "lock", {"action": "acquire", "owner": owner})
    if lk.status_code == 200 and not lk.json().get("acquired"):
        log(f"SKIP: another publisher run is in progress ({lk.json().get('holder')})."); return 0
    try:
        return run(state)
    finally:
        if lk.status_code == 200:
            api("POST", "lock", {"action": "release", "owner": owner})


STATS = {}


def run(state):
    log(f"site plugin={state['plugin']} wp={state['wp']} theme={state['theme']} items={len(state['items'])}")

    # 1. plugin self-update
    manifest = json.load(open(os.path.join(ROOT, "dist", "plugin.json"), encoding="utf-8"))
    def vt(v): return tuple(int(x) for x in v.split("."))
    if vt(manifest["version"]) > vt(state["plugin"]) and not DRY:
        u = api("POST", "self-update")
        log("self-update:", u.status_code, u.text[:400])
        try:
            pr = api("POST", "purge")
            log("purge:", pr.status_code, pr.text[:200])
        except Exception as e:
            log("purge failed:", e)
        state = api("GET", "state").json()

    by_key = {i["key"]: i for i in state["items"] if i["key"]}
    pages, posts = load_items("pages"), load_items("posts")
    managed_slugs = {i["slug"] for i in pages + posts}
    live = {i["slug"] for i in state["items"] if i["status"] == "publish"} | {i["slug"] for i in pages if i.get("status", "publish") == "publish"}
    recorded = {k: v["hash"] for k, v in by_key.items()}

    # 2. pages — always kept in sync
    for item in pages:
        resolve(item, live, managed_slugs)
        if recorded.get(item["key"]) != item["hash"] and upsert(item):
            recorded[item["key"]] = item["hash"]

    # 3. site configuration (runs only when content/site.json changes)
    site_path = os.path.join(ROOT, "content", "site.json")
    if os.path.exists(site_path):
        site = json.load(open(site_path, encoding="utf-8"))
        h = hashlib.sha256(json.dumps(site, ensure_ascii=False, sort_keys=True).encode()).hexdigest()[:16]
        if h != state.get("site_hash") and not DRY:
            if site.get("hide_ids"):
                res = api("POST", "status", {"ids": site["hide_ids"], "status": "private"})
                log("hide old posts:", res.status_code, res.text[:300])
            opt = {k: site[k] for k in ("categories", "plugin", "site") if k in site}
            res = api("POST", "options", opt)
            log("options:", res.status_code, res.text[:300])
            if site.get("menus"):
                res = api("POST", "menu", {"menus": site["menus"]})
                log("menus:", res.status_code, res.text[:600])
            api("POST", "options", {"hash": h})

    # 4. posts — new ones are drip-published (DAILY_POST_LIMIT per KST day)
    today = dt.datetime.now(KST).date()
    published_today = sum(1 for i in state["items"] if i["key"] and i["type"] == "post" and i["status"] == "publish" and i["date"][:10] == today.isoformat())
    week_from = (today - dt.timedelta(days=6)).isoformat()
    published_week = sum(1 for i in state["items"] if i["key"] and i["type"] == "post" and i["status"] == "publish" and i["date"][:10] >= week_from)
    budget = max(0, min(LIMIT - published_today, WEEK_LIMIT - published_week))
    h0, h1 = (int(x) for x in HOURS.split("-"))
    if not (h0 <= dt.datetime.now(KST).hour <= h1):
        budget = 0
    waiting = 0
    for item in sorted(posts, key=lambda x: (x.get("order", 9999), x["key"])):
        if item["key"] in recorded:
            continue
        nb = item.get("not_before")
        if (nb and dt.date.fromisoformat(nb) > today) or budget <= 0:
            waiting += 1; continue
        live.add(item["slug"])
        resolve(item, live, managed_slugs)
        if upsert(item):
            recorded[item["key"]] = item["hash"]; budget -= 1
    log(f"posts: published_today={published_today} published_7d={published_week} remaining_budget={budget} waiting_in_queue={waiting}")
    STATS["waiting"] = waiting

    # 5. re-sync anything whose content or resolved links changed
    for item in pages + posts:
        if item["key"] not in recorded:
            continue
        resolve(item, live, managed_slugs)
        if recorded[item["key"]] != item["hash"] and upsert(item):
            recorded[item["key"]] = item["hash"]

    # 6. snapshot for monitoring
    state = api("GET", "state").json()
    snap = {"plugin": state["plugin"], "blog_public": state["blog_public"], "show_on_front": state["show_on_front"], "menu_locations": list(state["menu_locations"] or {}),
            "managed": [[i["id"], i["status"], i["key"], i["chars"]] for i in state["items"] if i["key"]],
            "unmanaged_public": [[i["id"], i["type"], i["title"][:24]] for i in state["items"] if not i["key"] and i["status"] == "publish"],
            "options": state["options"], "categories": [[c["slug"], c["count"]] for c in state["categories"]]}
    if state.get("cache_probe"):
        log("CACHE_PROBE " + json.dumps({"probe": state["cache_probe"], "plugins": state.get("active_plugins")}, ensure_ascii=False))
    log("PICKLOG_STATE " + json.dumps(snap, ensure_ascii=False))
    now = dt.datetime.now(KST)
    if now.hour == REPORT_HOUR:
        today = now.date().isoformat()
        new = [i["title"] for i in state["items"] if i["key"] and i["type"] == "post" and i["status"] == "publish" and i["date"][:10] == today]
        live = sum(1 for i in state["items"] if i["key"] and i["type"] == "post" and i["status"] == "publish")
        lines = [f"📋 픽로그 {now.month}/{now.day} 발행 보고"]
        lines.append(f"✅ 오늘 새 글 {len(new)}개" if new else "오늘 새로 발행된 글은 없어요")
        lines += ["· " + t[:28] for t in new[:3]]
        lines.append(f"📚 공개 글 {live}개 · 대기 {STATS.get('waiting', 0)}개")
        lines.append("⚠️ 오류 있음 (로그 확인)" if ERRORS else "오류 없음")
        notify("\n".join(lines), key=f"picklog-daily-{today}", cooldown_hours=20)
    return 0


if __name__ == "__main__":
    try:
        code = main()
    except Exception as e:  # unexpected crash: report it, then fail the run
        log(f"ERROR: publisher crashed: {type(e).__name__}: {e}")
        code = 1
    if ERRORS:
        notify("⚠️ 픽로그 자동 발행 오류\n" + ERRORS[0][7:170], key="picklog-error", cooldown_hours=6)
    sys.exit(code)
