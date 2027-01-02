const express = require('express');
const { spawn } = require('child_process');

const app = express();
const PORT = process.env.PORT || 10000;
const SECRET = process.env.STREAM_SECRET;

// Real YouTube video IDs are always exactly 11 characters of this set --
// rejecting anything else up front means yt-dlp is never invoked with
// attacker-controlled input.
function isValidYoutubeId(id) {
    return typeof id === 'string' && /^[a-zA-Z0-9_-]{11}$/.test(id);
}

// Streams the video straight from yt-dlp's stdout to the HTTP response as
// it downloads -- never buffers the whole file in memory or on disk here,
// which matters on a free-tier container with limited RAM/storage.
// No Range/seek support: a live subprocess pipe can't serve arbitrary byte
// ranges the way a real file on disk can, so scrubbing ahead in the
// player won't work. Accepted trade-off for a free proxy; the main app's
// own lessonFile() route is what the student's browser actually talks to.
app.get('/stream', (req, res) => {
    const { id, key } = req.query;

    if (!SECRET || key !== SECRET) {
        return res.status(403).send('Forbidden');
    }
    if (!isValidYoutubeId(id)) {
        return res.status(400).send('Invalid video id');
    }

    const url = `https://www.youtube.com/watch?v=${id}`;
    const ytdlp = spawn('yt-dlp', [
        '-f', 'best[ext=mp4]/best',
        '-o', '-',
        '--no-playlist',
        '--no-part',
        '--quiet',
        '--no-warnings',
        url,
    ]);

    res.setHeader('Content-Type', 'video/mp4');
    res.setHeader('Cache-Control', 'no-store');

    let headersWritten = false;
    ytdlp.stdout.once('data', () => { headersWritten = true; });
    ytdlp.stdout.pipe(res);

    ytdlp.stderr.on('data', (chunk) => console.error(`yt-dlp: ${chunk}`));

    ytdlp.on('error', (err) => {
        console.error('Failed to start yt-dlp', err);
        if (!headersWritten && !res.headersSent) res.status(500).send('Stream error');
    });

    // The requester (the main app) disconnected -- stop downloading
    // immediately rather than keep pulling the video nobody is
    // receiving anymore.
    req.on('close', () => ytdlp.kill('SIGKILL'));
});

// Thumbnail endpoint: same trust boundary as /stream (requires the shared
// key) so a thumbnail request can't be used to probe arbitrary video IDs
// either, even though the image itself is public on YouTube's CDN.
app.get('/thumbnail', async (req, res) => {
    const { id, key } = req.query;

    if (!SECRET || key !== SECRET) {
        return res.status(403).send('Forbidden');
    }
    if (!isValidYoutubeId(id)) {
        return res.status(400).send('Invalid video id');
    }

    try {
        const upstream = await fetch(`https://img.youtube.com/vi/${id}/hqdefault.jpg`);
        if (!upstream.ok) {
            return res.status(upstream.status).send('Thumbnail unavailable');
        }
        res.setHeader('Content-Type', upstream.headers.get('content-type') || 'image/jpeg');
        res.setHeader('Cache-Control', 'public, max-age=86400');
        const buffer = Buffer.from(await upstream.arrayBuffer());
        res.send(buffer);
    } catch (err) {
        console.error('Thumbnail fetch failed', err);
        res.status(502).send('Thumbnail fetch failed');
    }
});

app.get('/', (req, res) => res.send('ok'));

app.listen(PORT, () => console.log(`youtube-proxy listening on ${PORT}`));
