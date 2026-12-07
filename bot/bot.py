#!/usr/bin/env python3
"""Front-end bot: a video in, the clip service does the work, the results back out.

This process does no encoding and never touches YouTube. It receives a video,
hands it to the PHP service, waits, and delivers the sticker, the vertical clip
and the WhatsApp square. That is why it fits on a 256MB host: no ffmpeg, no
yt-dlp, just HTTP.

Rules kept from the earlier build:
1. One job at a time. The service may be slower than us; we must not pile up.
2. The upload is kept, one per chat, so "لقطة تانية" can ask for another moment
   from the same video without him sending it again.
3. A file over Telegram's 20MB bot download limit is refused in one clear line.
"""
import json, os, queue, re, shutil, sqlite3, sys, tempfile, threading, time, traceback

import requests  # only for multipart uploads

import apiclient

API = "https://api.telegram.org/bot{token}/{method}"
SOCIAL_RE = re.compile(r"(?:youtube\.com|youtu\.be|tiktok\.com|instagram\.com|instagr\.am|"
                       r"facebook\.com|fb\.watch|fb\.me)", re.I)
MEDIA_LINK_RE = re.compile(r"https?://\S+\.(?:mp4|mov|m4v|webm|mkv|avi)(?:\?\S*)?$", re.I)
DATA_DIR = os.environ.get("DATA_DIR", "/data")
WORK_DIR = os.path.join(DATA_DIR, "work")
UPLOAD_DIR = os.path.join(DATA_DIR, "uploads")
DB_PATH = os.path.join(DATA_DIR, "bot.sqlite3")
MAX_UPLOAD_BYTES = 20 * 1024 * 1024   # Bot API getFile refuses more, for any bot
VIDEO_EXT = {".mp4", ".mov", ".mkv", ".webm", ".m4v", ".avi", ".3gp", ".mpg", ".mpeg"}
POLL_TIMEOUT = 420
SLOW_AFTER = 25

MSG = {
    "start": "ابعتلي لينك يوتيوب، أو نزّل الفيديو نفسه هنا، وأنا أطلعلك أحسن لقطة منه.\n"
             "هجبلك ستيكر، وفيديو بالصوت، ونسخة مربعة تتضاف ستيكر في الواتس.",
    "upload_working": "استلمت الفيديو، برفعه للسيرفر…",
    "url_working": "استلمت اللينك، بنزّل الفيديو…",
    "social_blocked": "لينكات يوتيوب وتيك توك وانستجرام وفيسبوك مش بتشتغل من السيرفر. "
                      "نزّل الفيديو على جهازك وابعته هنا، وأنا هطلعلك اللقطة.",
    "encoding": "بجهز اللقطة… استنى شوية",
    "slow": "الموقع لسه بيشتغل على اللقطة. استنى شوية كمان.",
    "busy": "في لقطة بتتجهز دلوقتي. استنى تخلص وبعدين ابعت التاني.",
    "no_link": "ابعتلي الفيديو نفسه هنا، أو لينك مباشر لملف فيديو.",
    "too_big": "الفيديو كبير أوي. تيليجرام مش بيسمح للبوت ينزّل أكتر من 20 ميجا. "
               "ابعت حاجة أصغر.",
    "failed": "حصلت مشكلة وأنا بجهز اللقطة. جرب تاني بعد شوية.",
    "api_down": "السيرفر مش راضي يرد دلوقتي. جرب بعد شوية.",
    "another": "بجيب لقطة تانية…",
    "no_more": "مفيش لقطات تانية في الفيديو ده.",
    "no_wa": "مفيش نسخة مربعة في الرد ده.",
}


class Telegram:
    """Thin Bot API client. Every method returns parsed JSON or raises."""

    def __init__(self, token, timeout=120):
        self.token = token
        self.timeout = timeout

    def call(self, method, files=None, **params):
        url = API.format(token=self.token, method=method)
        if files:
            r = requests.post(url, data=params, files=files, timeout=self.timeout)
        else:
            r = requests.post(url, json=params, timeout=self.timeout)
        data = r.json()
        if not data.get("ok"):
            raise RuntimeError(f"{method}: {data.get('description')}")
        return data["result"]

    def get_updates(self, offset, timeout=50):
        return self.call("getUpdates", offset=offset, timeout=timeout,
                         allowed_updates=["message", "callback_query"])

    def send_message(self, chat_id, text, keyboard=None):
        params = {"chat_id": chat_id, "text": text, "disable_web_page_preview": True}
        if keyboard:
            params["reply_markup"] = json.dumps({"inline_keyboard": keyboard})
        return self.call("sendMessage", **params)

    def edit_text(self, chat_id, message_id, text, keyboard=None):
        params = {"chat_id": chat_id, "message_id": message_id, "text": text}
        if keyboard:
            params["reply_markup"] = json.dumps({"inline_keyboard": keyboard})
        try:
            return self.call("editMessageText", **params)
        except RuntimeError:
            return None          # the message may be too old to edit; not worth failing a job

    def answer_callback(self, callback_id, text=None):
        params = {"callback_query_id": callback_id}
        if text:
            params["text"] = text
        return self.call("answerCallbackQuery", **params)

    def get_file(self, file_id):
        return self.call("getFile", file_id=file_id)

    def download_file(self, file_path, dest, max_bytes=MAX_UPLOAD_BYTES):
        url = f"https://api.telegram.org/file/bot{self.token}/{file_path}"
        n = 0
        os.makedirs(os.path.dirname(dest), exist_ok=True)
        with requests.get(url, stream=True, timeout=180) as r:
            if r.status_code != 200:
                raise RuntimeError(f"download {r.status_code}")
            with open(dest, "wb") as fh:
                for chunk in r.iter_content(256 * 1024):
                    n += len(chunk)
                    if n > max_bytes:
                        raise RuntimeError("too big")
                    fh.write(chunk)
        return n

    def send_sticker(self, chat_id, path, reply_to=None):
        with open(path, "rb") as fh:
            return self.call("sendSticker", files={"sticker": fh}, chat_id=chat_id,
                             **({"reply_to_message_id": reply_to} if reply_to else {}))

    def send_video(self, chat_id, path, caption=None, reply_to=None):
        with open(path, "rb") as fh:
            params = {"chat_id": chat_id, "supports_streaming": "true"}
            if caption:
                params["caption"] = caption[:1000]
            if reply_to:
                params["reply_to_message_id"] = reply_to
            return self.call("sendVideo", files={"video": fh}, **params)

    def send_document(self, chat_id, path, caption=None):
        with open(path, "rb") as fh:
            params = {"chat_id": chat_id}
            if caption:
                params["caption"] = caption[:1000]
            return self.call("sendDocument", files={"document": fh}, **params)

    def send_voice(self, chat_id, path, reply_to=None):
        with open(path, "rb") as fh:
            return self.call("sendVoice", files={"voice": fh}, chat_id=chat_id,
                             **({"reply_to_message_id": reply_to} if reply_to else {}))


def db():
    os.makedirs(DATA_DIR, exist_ok=True)
    conn = sqlite3.connect(DB_PATH, timeout=10)
    conn.execute("""CREATE TABLE IF NOT EXISTS jobs(
        chat_id INTEGER PRIMARY KEY, src TEXT, index_ INTEGER, candidates INTEGER,
        window TEXT, dir TEXT, updated REAL, kind TEXT DEFAULT 'file')""")
    cols = [row[1] for row in conn.execute("PRAGMA table_info(jobs)")]
    if "kind" not in cols:
        conn.execute("ALTER TABLE jobs ADD COLUMN kind TEXT DEFAULT 'file'")
    return conn


def drop_backlog(api):
    """The container has no persistent disk, so anything pending at startup was sent
    before a restart, and some of it may already have been answered. A negative offset
    makes Telegram forget every older update, and we continue after the newest one.
    Losing a message sent during a five-second restart is fine: he sends it again."""
    try:
        updates = api.call("getUpdates", offset=-1, timeout=0,
                           allowed_updates=["message", "callback_query"])
    except Exception as exc:
        print("could not drop the backlog:", exc, file=sys.stderr)
        return 0
    if not updates:
        return 0
    newest = max(int(up.get("update_id", 0)) for up in updates)
    print("dropped the backlog, resuming after update %d" % newest, flush=True)
    return newest + 1


def save_job(chat_id, src, index_, candidates, window, workdir, kind="file"):
    with db() as conn:
        conn.execute("INSERT OR REPLACE INTO jobs(chat_id,src,index_,candidates,window,dir,updated,kind)"
                     " VALUES (?,?,?,?,?,?,?,?)",
                     (chat_id, src, index_, candidates, json.dumps(window or []), workdir, time.time(), kind))


def load_job(chat_id):
    with db() as conn:
        row = conn.execute("SELECT src,index_,candidates,window,dir,kind FROM jobs WHERE chat_id=?",
                           (chat_id,)).fetchone()
    if not row:
        return None
    return {"src": row[0], "index": row[1], "candidates": row[2],
            "window": json.loads(row[3] or "[]"), "dir": row[4], "kind": row[5] or "file"}


def keyboard(index, candidates):
    row1 = [{"text": "🎬 فيديو بالصوت", "callback_data": "video"},
            {"text": "🎙️ صوت بس", "callback_data": "voice"}]
    row2 = [{"text": "🧩 ستيكر", "callback_data": "sticker"},
            {"text": "🔲 نسخة الواتس", "callback_data": "wa"}]
    if index + 1 < candidates:
        row2.append({"text": "🎲 لقطة تانية", "callback_data": "another"})
    return [row1, row2]


def stamp(seconds):
    try:
        m, s = divmod(int(float(seconds)), 60)
        return f"{m}:{s:02d}"
    except (TypeError, ValueError):
        return "?"


def _video_upload(msg):
    """A video the user sent: as a video, a round video note, or as a file."""
    for key in ("video", "video_note"):
        if msg.get(key):
            return msg[key]
    doc = msg.get("document")
    if doc:
        name = (doc.get("file_name") or "").lower()
        mime = doc.get("mime_type") or ""
        if mime.startswith("video/") or os.path.splitext(name)[1] in VIDEO_EXT:
            return doc
    return None


def prune_uploads(keep_hours=24):
    """One upload per chat is kept so "لقطة تانية" still has a source. Work dirs
    hold the delivered files and go after six hours, or 3GB fills up."""
    for root, hours in ((UPLOAD_DIR, keep_hours), (WORK_DIR, 6)):
        try:
            for name in os.listdir(root):
                full = os.path.join(root, name)
                if time.time() - os.path.getmtime(full) > hours * 3600:
                    shutil.rmtree(full, ignore_errors=True) if os.path.isdir(full) else os.remove(full)
        except OSError:
            pass


def fetch_direct(url, dest, max_bytes=MAX_UPLOAD_BYTES):
    """Download a direct video file link (not a page). Streams, so a big file cannot
    fill memory, and stops at the same limit Telegram imposes."""
    headers = {"User-Agent": "Mozilla/5.0 (compatible; clipbot/1.0)"}
    n = 0
    with requests.get(url, headers=headers, stream=True, timeout=120) as r:
        if r.status_code not in (200, 206):
            raise RuntimeError(f"link {r.status_code}")
        ctype = (r.headers.get("Content-Type") or "").lower()
        if ctype and not (ctype.startswith("video/") or "octet-stream" in ctype):
            raise RuntimeError(f"not a video ({ctype[:40]})")
        os.makedirs(os.path.dirname(dest), exist_ok=True)
        with open(dest, "wb") as fh:
            for chunk in r.iter_content(256 * 1024):
                n += len(chunk)
                if n > max_bytes:
                    raise RuntimeError("too big")
                fh.write(chunk)
    if n < 1024:
        raise RuntimeError("empty file")
    return n


def run_job(src, index, workdir, api, chat_id, status_id=None, reply_to=None, kind="file"):
    """Send the video, or the link, to the service; wait; download and deliver.
    Which one it is only changes the call: the site owns the rest."""
    try:
        if kind == "url":
            answer = apiclient.submit_url(src, index=index)
        else:
            answer = apiclient.submit_file(src, index=index)
        job_id = apiclient.job_id_of(answer)
    except (apiclient.ApiError, requests.RequestException) as exc:
        print("submit failed:", exc, file=sys.stderr)
        raise RuntimeError("api")

    slow_said = []

    def on_wait(state, elapsed):
        if status_id and elapsed > SLOW_AFTER and not slow_said:
            slow_said.append(1)
            api.edit_text(chat_id, status_id, MSG["slow"])

    try:
        answer = apiclient.wait(job_id, timeout=POLL_TIMEOUT, on_wait=on_wait)
    except apiclient.ApiError as exc:
        print("job failed:", exc, file=sys.stderr)
        raise RuntimeError(f"api {exc}")
    except requests.RequestException as exc:
        print("poll failed:", exc, file=sys.stderr)
        raise RuntimeError("api")

    files = apiclient.fetch_outputs(answer, workdir)
    if not files.get("video") and not files.get("sticker"):
        raise RuntimeError("api empty answer")

    window = answer.get("window") or answer.get("snapped") or []
    candidates = answer.get("candidates") or 1
    save_job(chat_id, src, index, int(candidates), window, workdir, kind)

    caption = "⏱ %s — %s" % (stamp(window[0]), stamp(window[1])) if len(window) >= 2 else None
    if files.get("sticker"):
        api.send_sticker(chat_id, files["sticker"], reply_to=reply_to)
    if files.get("video"):
        api.send_video(chat_id, files["video"], caption=caption, reply_to=reply_to)
    if files.get("wa"):
        api.send_document(chat_id, files["wa"], caption="نسخة الواتس: نزّلها وضيفها ستيكر من الواتس")
    if files.get("voice"):
        api.send_voice(chat_id, files["voice"])
    api.send_message(chat_id, "لو عايز حاجة تانية من نفس اللقطة:",
                     keyboard=keyboard(index, int(candidates)))
    return files


class _Skip(Exception):
    """This job already told the user why it cannot run; just release the slot."""


def worker(api, jobs, busy):
    os.makedirs(WORK_DIR, exist_ok=True)
    os.makedirs(UPLOAD_DIR, exist_ok=True)
    while True:
        chat_id, kind, src, index, reply_to = jobs.get()
        busy.set()
        workdir = tempfile.mkdtemp(dir=WORK_DIR)
        try:
            job_kind = "url" if kind == "url" else "file"
            if kind == "again":
                previous = load_job(chat_id)
                if not previous or not previous["src"]:
                    api.send_message(chat_id, MSG["no_link"])
                    raise _Skip()
                src, job_kind = previous["src"], previous["kind"]
                if job_kind == "file" and not os.path.exists(src):
                    api.send_message(chat_id, MSG["no_link"])
                    raise _Skip()
            elif kind == "linkfile":
                dest = os.path.join(UPLOAD_DIR, f"{chat_id}.upload")
                try:
                    fetch_direct(src, dest)
                except RuntimeError as exc:
                    print("direct link failed:", exc, file=sys.stderr)
                    api.send_message(chat_id, MSG["too_big"] if "big" in str(exc).lower() else MSG["failed"])
                    raise _Skip()
                src, job_kind = dest, "file"
            elif kind == "file":
                dest = os.path.join(UPLOAD_DIR, f"{chat_id}.upload")
                try:
                    meta = api.get_file(src)
                    api.download_file(meta["file_path"], dest)
                except RuntimeError as exc:
                    print("upload fetch failed:", exc, file=sys.stderr)
                    api.send_message(chat_id, MSG["too_big"] if "big" in str(exc).lower() else MSG["failed"])
                    raise _Skip()
                src = dest
            prune_uploads()
            sent = None
            if kind != "again":
                sent = api.send_message(chat_id, MSG["url_working"] if kind == "url" else MSG["upload_working"])
            try:
                run_job(src, index, workdir, api, chat_id,
                        status_id=(sent or {}).get("message_id"), reply_to=reply_to, kind=job_kind)
            except RuntimeError as exc:
                text = str(exc)
                api.send_message(chat_id, MSG["api_down"] if text.startswith("api") else MSG["failed"])
                print("job error:", exc, file=sys.stderr)
        except _Skip:
            pass
        except Exception:
            traceback.print_exc()
            api.send_message(chat_id, MSG["failed"])
        finally:
            busy.clear()
            jobs.task_done()


def handle_message(api, msg, jobs, busy):
    chat_id = msg["chat"]["id"]
    text = msg.get("text") or msg.get("caption") or ""
    if text.startswith("/start") or text.startswith("/help"):
        api.send_message(chat_id, MSG["start"])
        return
    up = _video_upload(msg)
    if up:
        if busy.is_set():
            api.send_message(chat_id, MSG["busy"])
            return
        if (up.get("file_size") or 0) > MAX_UPLOAD_BYTES:
            api.send_message(chat_id, MSG["too_big"])
            return
        jobs.put((chat_id, "file", up["file_id"], 0, msg.get("message_id")))
        return
    if SOCIAL_RE.search(text):
        api.send_message(chat_id, MSG["social_blocked"])
        return
    direct = MEDIA_LINK_RE.search(text)
    if direct:
        if busy.is_set():
            api.send_message(chat_id, MSG["busy"])
            return
        jobs.put((chat_id, "linkfile", direct.group(0), 0, msg.get("message_id")))
        return
    api.send_message(chat_id, MSG["no_link"])


def handle_callback(api, cb, jobs, busy):
    chat_id = cb["message"]["chat"]["id"]
    data = cb.get("data") or ""
    api.answer_callback(cb["id"])
    job = load_job(chat_id)
    if not job:
        api.send_message(chat_id, MSG["no_link"])
        return
    if data == "another":
        if busy.is_set():
            api.send_message(chat_id, MSG["busy"])
            return
        nxt = job["index"] + 1
        if nxt >= job["candidates"]:
            api.send_message(chat_id, MSG["no_more"])
            return
        api.send_message(chat_id, MSG["another"])
        jobs.put((chat_id, "again", job["src"], nxt, None))
        return
    path = {"video": "video.mp4", "sticker": "sticker.webm",
            "wa": "wa.mp4", "voice": "voice.ogg"}.get(data)
    if not path:
        return
    full = os.path.join(job["dir"], path)
    if not os.path.exists(full):
        api.send_message(chat_id, MSG["no_wa"] if data == "wa" else MSG["failed"])
        return
    if data == "video":
        api.send_video(chat_id, full)
    elif data == "sticker":
        api.send_sticker(chat_id, full)
    elif data == "wa":
        api.send_document(chat_id, full, caption="نسخة الواتس: نزّلها وضيفها ستيكر من الواتس")
    else:
        api.send_voice(chat_id, full)


def main():
    token = os.environ["TELEGRAM_BOT_TOKEN"]
    os.makedirs(WORK_DIR, exist_ok=True)
    os.makedirs(UPLOAD_DIR, exist_ok=True)
    print("BOT starting; api=%s" % (apiclient.BASE or "NOT CONFIGURED"), flush=True)
    if not apiclient.configured():
        print("WARNING: CLIP_API_BASE is empty, every job will fail", flush=True)
    api = Telegram(token)
    jobs, busy = queue.Queue(), threading.Event()
    threading.Thread(target=worker, args=(api, jobs, busy), daemon=True).start()
    offset = drop_backlog(api)
    while True:
        try:
            updates = api.get_updates(offset)
        except Exception as exc:
            print("poll error:", exc, file=sys.stderr)
            time.sleep(5)
            continue
        for up in updates:
            offset = up["update_id"] + 1
            try:
                if "message" in up:
                    handle_message(api, up["message"], jobs, busy)
                elif "callback_query" in up:
                    handle_callback(api, up["callback_query"], jobs, busy)
            except Exception:
                traceback.print_exc()


if __name__ == "__main__":
    main()
