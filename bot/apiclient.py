"""Client for the PHP clip service. All encoding happens there; this side only
moves bytes and talks HTTP.

The endpoints are still being written, so everything that could differ is a
constant here or an environment variable:

    CLIP_API_BASE     e.g. https://clip-site.onrender.com      (required)
    CLIP_API_TOKEN    the shared token, sent as a bearer header
    CLIP_API_SUBMIT   default /api/clip
    CLIP_API_STATUS   default /api/clip/{id}
    CLIP_API_TIMEOUT  seconds to wait for one HTTP answer, default 30

Field names in the answer are matched loosely (sticker / sticker_url /
files.sticker) so a naming choice on the PHP side does not break delivery.
"""
import os
import time

import requests

BASE = os.environ.get("CLIP_API_BASE", "").rstrip("/")
TOKEN = os.environ.get("CLIP_API_TOKEN", "")
SUBMIT_PATH = os.environ.get("CLIP_API_SUBMIT", "/api/clip")
STATUS_PATH = os.environ.get("CLIP_API_STATUS", "/api/clip/{id}")
HTTP_TIMEOUT = int(os.environ.get("CLIP_API_TIMEOUT", "30"))

DONE = {"done", "ready", "finished", "complete", "completed", "success", "ok"}
FAILED = {"failed", "error", "canceled", "cancelled"}

# name in our world -> possible keys in their answer
OUTPUT_KEYS = {
    "sticker": ("sticker", "sticker_url", "stickerUrl", "webm", "webm_url"),
    "video": ("video", "video_url", "videoUrl", "clip", "clip_url", "mp4", "mp4_url"),
    "wa": ("wa", "wa_url", "waUrl", "whatsapp", "whatsapp_url", "square", "square_url"),
    "voice": ("voice", "voice_url", "voiceUrl", "audio", "audio_url", "ogg", "ogg_url"),
}
EXT = {"sticker": ".webm", "video": ".mp4", "wa": ".mp4", "voice": ".ogg"}


class ApiError(Exception):
    """Something went wrong on the service side; the message is safe to log."""


def configured():
    return bool(BASE)


def _url(path, **kw):
    if not BASE:
        raise ApiError("CLIP_API_BASE is not set")
    return BASE + path.format(**kw)


def _headers():
    return {"Authorization": f"Bearer {TOKEN}"} if TOKEN else {}


def _json(resp):
    if resp.status_code >= 400:
        raise ApiError(f"{resp.status_code}: {resp.text[:300]}")
    try:
        return resp.json()
    except ValueError:
        raise ApiError(f"not json: {resp.text[:200]}")


def submit_file(path, index=0, length=8):
    """Upload a local video and start a job. Returns the service's answer."""
    name = os.path.basename(path)
    with open(path, "rb") as fh:
        resp = requests.post(
            _url(SUBMIT_PATH),
            headers=_headers(),
            files={"file": (name, fh, "video/mp4")},
            data={"index": str(index), "length": str(length)},
            timeout=max(HTTP_TIMEOUT, 180),
        )
    return _json(resp)


def submit_url(url, index=0, length=8):
    """Ask the service to fetch a link itself."""
    resp = requests.post(
        _url(SUBMIT_PATH),
        headers=_headers(),
        json={"url": url, "index": index, "length": length},
        timeout=max(HTTP_TIMEOUT, 60),
    )
    return _json(resp)


def job_id_of(answer):
    for key in ("id", "job_id", "jobId", "job", "uuid"):
        if isinstance(answer.get(key), (str, int)):
            return str(answer[key])
    raise ApiError(f"no job id in {str(answer)[:200]}")


def status(job_id):
    return _json(requests.get(_url(STATUS_PATH, id=job_id), headers=_headers(),
                              timeout=HTTP_TIMEOUT))


def wait(job_id, timeout=300, interval=3, on_wait=None):
    """Poll until the job is done. on_wait(state, seconds_elapsed) is called each round."""
    started = time.time()
    while True:
        answer = status(job_id)
        state = str(answer.get("status") or answer.get("state") or "").lower()
        if on_wait:
            on_wait(state, time.time() - started)
        if state in DONE:
            return answer
        if state in FAILED:
            raise ApiError(str(answer.get("error") or answer.get("message") or "the site failed")[:300])
        if time.time() - started > timeout:
            raise ApiError(f"still not done after {timeout}s")
        time.sleep(interval)


def _dig(answer, keys):
    """Look for one of these keys at the top level, then inside files/outputs/result."""
    for container in (answer, answer.get("files"), answer.get("outputs"), answer.get("result")):
        if not isinstance(container, dict):
            continue
        for key in keys:
            value = container.get(key)
            if isinstance(value, str) and value:
                return value
    return None


def outputs(answer):
    """Map of our output names to URLs, for whatever the service produced."""
    found = {}
    for name, keys in OUTPUT_KEYS.items():
        url = _dig(answer, keys)
        if url:
            found[name] = url
    return found


def download(url, dest):
    """Save a URL to dest. Absolute or relative to the service base."""
    full = url if url.startswith("http") else BASE + "/" + url.lstrip("/")
    with requests.get(full, headers=_headers(), stream=True, timeout=180) as resp:
        if resp.status_code >= 400:
            raise ApiError(f"download {resp.status_code}")
        with open(dest, "wb") as fh:
            for chunk in resp.iter_content(256 * 1024):
                fh.write(chunk)
    return dest


def fetch_outputs(answer, outdir, want=("sticker", "video", "wa", "voice")):
    """Download every output the service returned. Missing ones are simply absent."""
    saved = {}
    for name, url in outputs(answer).items():
        if name not in want:
            continue
        dest = os.path.join(outdir, name + EXT.get(name, ".bin"))
        try:
            download(url, dest)
            saved[name] = dest
        except (ApiError, requests.RequestException) as exc:
            print(f"could not fetch {name}: {exc}", flush=True)
    return saved
