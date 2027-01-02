FROM node:20-slim

# python3/pip for yt-dlp, ffmpeg for muxing separate video+audio streams
# into one file when a video has no single pre-muxed format available.
RUN apt-get update && apt-get install -y --no-install-recommends \
        python3 python3-pip ffmpeg ca-certificates \
    && rm -rf /var/lib/apt/lists/*

# --break-system-packages: Debian 12's PEP 668 guard against polluting the
# system Python is not a concern inside an isolated, single-purpose
# container image.
RUN pip3 install --no-cache-dir --break-system-packages -U yt-dlp

WORKDIR /app
COPY package.json ./
RUN npm install --omit=dev
COPY server.js ./

ENV PORT=10000
EXPOSE 10000
CMD ["node", "server.js"]
