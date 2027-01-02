# youtube-proxy

A small service that resolves and streams a YouTube video's actual bytes on
request. It exists because the main app (Hostinger shared hosting) has
`proc_open`/`exec`/`shell_exec` disabled, so it can never run `yt-dlp` or
`ffmpeg` itself. This service runs on a platform that allows real
containers (Render.com's free tier), and the main app calls it over plain
HTTPS -- no subprocess execution needed on the Hostinger side at all.

## How it fits together

1. A student clicks play on a lecture video.
2. The main app's `Student\CourseController::lessonFile()` route calls this
   service's `/stream` endpoint (server-to-server, not from the student's
   browser) and pipes the response straight back to the student.
3. The student's browser only ever talks to the main app's own domain --
   it never sees a youtube.com or googlevideo.com URL anywhere, not even
   in DevTools' Network tab.

## Deploying to Render.com (free tier, no credit card)

1. Go to https://render.com and sign up (free).
2. **New** -> **Web Service**.
3. Connect this GitHub repository.
4. Set **Root Directory** to `youtube-proxy` (this is a monorepo -- the
   main Laravel app lives in a sibling folder).
5. Render should auto-detect the `Dockerfile` in this folder and pick
   **Environment: Docker**. If it offers a choice, pick Docker, not a
   native Node buildpack (the native one won't have Python/ffmpeg).
6. Instance type: **Free**.
7. Add one environment variable under the service's **Environment** tab:
   - `STREAM_SECRET` = any long random string you make up (e.g. run
     `openssl rand -hex 32` anywhere, or just mash the keyboard for 40+
     characters). This is a shared password between this service and the
     main app -- write it down, you'll need to put the exact same value
     into the main app's `.env` as `YOUTUBE_PROXY_SECRET`.
8. Click **Create Web Service**. First deploy takes a few minutes (it's
   building a Docker image with ffmpeg in it).
9. Once deployed, Render gives you a URL like
   `https://youtube-proxy-xxxx.onrender.com`. That's what goes into the
   main app's `.env` as `YOUTUBE_PROXY_URL`.

### Known trade-off of the free tier

Render's free web services spin down after ~15 minutes with no requests.
The next request after that wakes it back up, which takes roughly
20-30 seconds before the first byte comes back -- so the very first video
played after a quiet period will have a noticeable delay before it starts.
After that it stays warm and responds immediately until it goes idle again.

## Testing it directly

```
curl "https://<your-service>.onrender.com/stream?id=dQw4w9WgXcQ&key=<your STREAM_SECRET>" -o test.mp4
```

A `403` means the key doesn't match what's set in Render's environment
variables. A `400` means the `id` isn't a valid-looking YouTube video ID.
