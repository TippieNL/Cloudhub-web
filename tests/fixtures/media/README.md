# Media fixtures

Real files, as an encoder writes them, for `tests/phase59_media_probe_test.php`
and `tests/http/media_run.php`. Made with ffmpeg's test pattern:

```bash
ffmpeg -f lavfi -i testsrc=size=320x240:rate=25:duration=2.5 -c:v libx264 -pix_fmt yuv420p a.mp4
ffmpeg -display_rotation 90 -i a.mp4 -c copy rot90.mp4              # 320x240 stored, shown 240x320, 2.52 s

src="-f lavfi -i testsrc=size=160x120:rate=10:duration=2"            # 160x120, 2 s
ffmpeg $src -c:v libx264 -pix_fmt yuv420p -movflags frag_keyframe+empty_moov -frag_duration 500000 frag.mp4
ffmpeg $src -c:v libvpx -b:v 50k clip.webm
ffmpeg $src -c:v libx264 -pix_fmt yuv420p clip.mkv
ffmpeg $src -c:v mpeg4 -q:v 20 clip.avi
ffmpeg $src -c:v libx264 -pix_fmt yuv420p clip.mov

ffmpeg -f lavfi -i testsrc=size=400x300:rate=1:duration=1 -frames:v 1 \
  -c:v libaom-av1 -still-picture 1 still.avif                        # 400x300
```

`ffprobe -show_entries stream=width,height:format=duration` gives the values the
tests expect.
