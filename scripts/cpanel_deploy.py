#!/usr/bin/env python3
"""Upload the built site to cPanel over HTTPS using the cPanel API.

Only files that changed since the last upload are sent. A manifest of
file hashes is kept on the server next to the site (.deploy-manifest.json).

Environment:
  CPANEL_HOST       host name or IP of the cPanel server (no https://, no port)
  CPANEL_USERNAME   cPanel account username
  CPANEL_API_TOKEN  API token created in cPanel > Security > Manage API Tokens
  CPANEL_DEPLOY_DIR folder relative to the cPanel home, e.g. public_html/staging
                    (an absolute /home/<user>/... path also works)
  CPANEL_PORT       optional, default 2083
  CPANEL_INSECURE   optional, "1" to skip TLS certificate checks (needed when
                    CPANEL_HOST is an IP address)
  LOCAL_DIR         optional, default site
  DRY_RUN           optional, "1" to only report what is on the server
  BACKUP_DIR        optional; on the first upload to a folder (no manifest yet),
                    any existing file that would be overwritten is copied here
                    first (relative to the cPanel home)
"""
import hashlib, json, mimetypes, os, re, ssl, sys, uuid
import urllib.parse, urllib.request, urllib.error

HOST = re.sub(r"^[a-zA-Z]+://", "", os.environ["CPANEL_HOST"].strip()).split("/")[0].split(":")[0]
PORT = os.environ.get("CPANEL_PORT", "2083").strip() or "2083"
USER = os.environ["CPANEL_USERNAME"].strip()
TOKEN = os.environ["CPANEL_API_TOKEN"].strip()
REMOTE = os.environ["CPANEL_DEPLOY_DIR"].strip().strip("/")
LOCAL = os.environ.get("LOCAL_DIR", "site")
MANIFEST = ".deploy-manifest.json"
BASE = f"https://{HOST}:{PORT}"

ctx = ssl.create_default_context()
if os.environ.get("CPANEL_INSECURE") == "1" or re.fullmatch(r"[0-9.]+", HOST):
    ctx.check_hostname = False
    ctx.verify_mode = ssl.CERT_NONE
AUTH = {"Authorization": f"cpanel {USER}:{TOKEN}"}


def call(path, params=None, data=None, headers=None):
    url = BASE + path + ("?" + urllib.parse.urlencode(params) if params else "")
    req = urllib.request.Request(url, data=data, headers={**AUTH, **(headers or {})}, method="POST" if data else "GET")
    try:
        with urllib.request.urlopen(req, context=ctx, timeout=120) as r:
            return json.loads(r.read().decode("utf-8", "replace"))
    except urllib.error.HTTPError as e:
        body = e.read().decode("utf-8", "replace")[:300]
        sys.exit(f"cPanel API {path} failed: HTTP {e.code} {body}")


def uapi(module, func, params=None, data=None, headers=None):
    return call(f"/execute/{module}/{func}", params, data, headers)


def api2(module, func, **params):
    p = {"cpanel_jsonapi_user": USER, "cpanel_jsonapi_apiversion": "2",
         "cpanel_jsonapi_module": module, "cpanel_jsonapi_func": func, **params}
    return call("/json-api/cpanel", p)


def sha(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(1 << 16), b""):
            h.update(chunk)
    return h.hexdigest()


def local_files():
    out = {}
    for root, _, files in os.walk(LOCAL):
        for name in files:
            full = os.path.join(root, name)
            out[os.path.relpath(full, LOCAL).replace(os.sep, "/")] = sha(full)
    return out


def remote_manifest():
    r = uapi("Fileman", "get_file_content", {"dir": REMOTE, "file": MANIFEST})
    if not r.get("status"):
        return {}
    try:
        return json.loads(r["data"]["content"])
    except Exception:
        return {}


made = set()


def ensure_dir(rel):
    """Create REMOTE/rel and its parents (relative to the cPanel home)."""
    parts = [p for p in (REMOTE + "/" + rel).strip("/").split("/") if p]
    for i in range(3, len(parts) + 1):  # skip "/home/<user>" itself
        d = "/" + "/".join(parts[:i])
        if d in made:
            continue
        parent, name = "/" + "/".join(parts[:i - 1]), parts[i - 1]
        api2("Fileman", "mkdir", path=parent, name=name)  # an "already exists" reply is fine
        made.add(d)


def upload(rel_dir, files):
    boundary = uuid.uuid4().hex
    body = bytearray()
    def field(name, value):
        body.extend(f"--{boundary}\r\nContent-Disposition: form-data; name=\"{name}\"\r\n\r\n{value}\r\n".encode())
    field("dir", (REMOTE + "/" + rel_dir).rstrip("/"))
    field("overwrite", "1")
    for i, (name, path) in enumerate(files, 1):
        ctype = mimetypes.guess_type(name)[0] or "application/octet-stream"
        body.extend(f"--{boundary}\r\nContent-Disposition: form-data; name=\"file-{i}\"; filename=\"{name}\"\r\nContent-Type: {ctype}\r\n\r\n".encode())
        with open(path, "rb") as f:
            body.extend(f.read())
        body.extend(b"\r\n")
    body.extend(f"--{boundary}--\r\n".encode())
    r = uapi("Fileman", "upload_files", data=bytes(body),
             headers={"Content-Type": f"multipart/form-data; boundary={boundary}"})
    if not r.get("status"):
        sys.exit(f"Upload to {rel_dir or '.'} failed: {r.get('errors')}")
    failed = [u for u in (r.get("data") or {}).get("uploads", []) if not u.get("status")]
    if failed:
        sys.exit(f"Some files failed in {rel_dir or '.'}: {failed}")


def resolve_home():
    global REMOTE
    r = uapi("Variables", "get_user_information", {"name": "home"})
    home = ((r.get("data") or {}).get("home") or "").rstrip("/")
    if not r.get("status") or not home:
        sys.exit(f"Could not log in to cPanel as {USER}: {r.get('errors')}")
    if not REMOTE.startswith(home.lstrip("/")):
        REMOTE = home.lstrip("/") + "/" + REMOTE
    REMOTE = "/" + REMOTE.lstrip("/")


def remote_names(rel_dir):
    """Names of files directly inside REMOTE/rel_dir (empty if the folder is missing)."""
    r = uapi("Fileman", "list_files", {"dir": (REMOTE + "/" + rel_dir).rstrip("/"), "types": "file"})
    if not r.get("status"):
        return set()
    return {e.get("file") for e in (r.get("data") or [])}


def file_text(rel_dir, name):
    r = uapi("Fileman", "get_file_content", {"dir": (REMOTE + "/" + rel_dir).rstrip("/"), "file": name})
    return r["data"]["content"] if r.get("status") else None


def main():
    resolve_home()
    want = local_files()
    have = remote_manifest()
    changed = sorted(p for p, h in want.items() if have.get(p) != h)
    print(f"{len(want)} files in the build, {len(changed)} to upload to {REMOTE}/ on {HOST}")

    existing = {}
    if not have:
        for d in sorted({p.rpartition("/")[0] for p in changed}):
            names = remote_names(d)
            for p in changed:
                pd, _, n = p.rpartition("/")
                if pd == d and n in names:
                    existing[p] = True
        print(f"First upload to this folder: {len(existing)} existing file(s) would be overwritten")
        for p in sorted(existing):
            print(f"  overwrite: {p}")

    if os.environ.get("DRY_RUN") == "1":
        print("Top-level files on the server now:", ", ".join(sorted(remote_names(""))))
        ht = file_text("", ".htaccess")
        print("----- current .htaccess on the server -----")
        print(ht if ht is not None else "(none)")
        print("----- end .htaccess -----")
        print("Dry run: nothing uploaded.")
        return

    backup = os.environ.get("BACKUP_DIR", "").strip().strip("/")
    if existing and backup:
        home = "/".join(REMOTE.split("/")[:3])
        dest_root = home + "/" + backup
        for p in sorted(existing):
            d, _, n = p.rpartition("/")
            parts = [x for x in (dest_root + "/" + d).strip("/").split("/") if x]
            for i in range(3, len(parts) + 1):
                api2("Fileman", "mkdir", path="/" + "/".join(parts[:i - 1]), name=parts[i - 1])
            src = (REMOTE + "/" + p)
            dst = ("/" + "/".join(parts))
            r = api2("Fileman", "fileop", op="copy", sourcefiles=src, destfiles=dst, doubledecode="0")
            ok = ((r.get("cpanelresult") or {}).get("event") or {}).get("result") == 1
            if not ok:
                sys.exit(f"Backup of {p} failed: {r}")
        print(f"Backed up {len(existing)} file(s) to {dest_root}/")

    removed = sorted(p for p in have if p not in want)
    if removed and os.environ.get("DRY_RUN") != "1":
        # Files we uploaded before that are no longer in the build go to the cPanel trash.
        for p in removed:
            r = api2("Fileman", "fileop", op="trash", sourcefiles=REMOTE + "/" + p, doubledecode="0")
            ok = ((r.get("cpanelresult") or {}).get("event") or {}).get("result") == 1
            print(f"  {'moved to trash' if ok else 'could not remove'}: {p}")

    if not changed and not removed:
        return
    by_dir = {}
    for p in changed:
        d, _, name = p.rpartition("/")
        by_dir.setdefault(d, []).append((name, os.path.join(LOCAL, p)))
    ensure_dir("")
    for d in sorted(by_dir):
        if d:
            ensure_dir(d)
        batch, size = [], 0
        for item in by_dir[d]:
            s = os.path.getsize(item[1])
            if batch and (size + s > 8 << 20 or len(batch) >= 20):
                upload(d, batch); batch, size = [], 0
            batch.append(item); size += s
        if batch:
            upload(d, batch)
        print(f"  uploaded {len(by_dir[d])} file(s) to {d or '.'}")
    tmp = os.path.join(os.environ.get("RUNNER_TEMP", "/tmp"), MANIFEST)
    with open(tmp, "w") as f:
        json.dump(want, f)
    upload("", [(MANIFEST, tmp)])
    print("Upload complete.")


if __name__ == "__main__":
    main()
