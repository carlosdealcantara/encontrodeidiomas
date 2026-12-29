"""
Pipeline Automatizado: Pill of the Day (Áudio -> Vídeo YouTube com Legenda Dinâmica e Branding)
Gera DOIS vídeos por episódio:
  - Horizontal 16:9 → ~/Downloads/pod<N>.mp4  (YouTube)
  - Vertical   9:16 → ~/Downloads/pod<N>v.mp4 (Reels / Shorts / TikTok)

Uso:
    python scripts/gerar_video_pod.py --pod 1 --url "https://www.youtube.com/watch?v=..."
    python scripts/gerar_video_pod.py --pod 2 --audio caminho/audio.ogg --url "https://..."
"""

import gc
import os
import sys

# Garante que CTranslate2 use oneDNN em vez do MKL no Windows ANTES de importar faster_whisper/ctranslate2
os.environ["CT2_USE_MKL"] = "0"
os.environ["KMP_DUPLICATE_LIB_OK"] = "TRUE"
if os.path.isdir(r"D:\huggingface_cache\hub"):
    os.environ.setdefault("HF_HOME", r"D:\huggingface_cache")

import json
import argparse
import subprocess
import re
from pathlib import Path
from faster_whisper import WhisperModel

try:
    import numpy as np
except ImportError:
    np = None

def get_downloads_dir():
    home = Path.home()
    downloads = home / "Downloads"
    if not downloads.exists():
        downloads.mkdir(parents=True, exist_ok=True)
    return downloads

def to_ass_time(seconds):
    h = int(seconds // 3600)
    m = int((seconds % 3600) // 60)
    s = seconds % 60
    return f"{h:01d}:{m:02d}:{s:05.2f}"

def get_audio_codec(audio_path):
    """Retorna o nome do codec do primeiro stream de áudio (ex: 'opus', 'aac', 'mp3')."""
    try:
        cmd = [
            "ffprobe", "-v", "error", "-select_streams", "a:0",
            "-show_entries", "stream=codec_name",
            "-of", "default=noprint_wrappers=1:nokey=1", audio_path
        ]
        res = subprocess.run(cmd, capture_output=True, text=True, check=True)
        return res.stdout.strip().lower()
    except Exception:
        return ""


def get_audio_duration(audio_path):
    cmd = [
        "ffprobe", "-v", "error", "-show_entries", "format=duration",
        "-of", "default=noprint_wrappers=1:nokey=1", audio_path
    ]
    res = subprocess.run(cmd, capture_output=True, text=True, check=True)
    return float(res.stdout.strip())


def transcribe_audio(audio_path):
    """Roda o Faster-Whisper 100% offline com large-v3-turbo e fallback local para small sob pressão de RAM."""
    print("🎧 [1/5] Transcrevendo áudio via Faster-Whisper (100% offline, oneDNN)...")
    temp_whisper_wav = None
    transcribe_input = audio_path
    if get_audio_codec(audio_path) == "opus":
        temp_whisper_wav = f"{audio_path}.libopus_tmp.wav"
        subprocess.run(
            ["ffmpeg", "-y", "-v", "error", "-c:a", "libopus", "-i", audio_path,
             "-ar", "16000", "-ac", "1", temp_whisper_wav],
            check=True
        )
        transcribe_input = temp_whisper_wav

    last_err = None
    try:
        for model_name, threads in (("large-v3-turbo", 4), ("large-v3-turbo", 1), ("small", 2)):
            model = None
            try:
                model = WhisperModel(model_name, device="cpu", compute_type="int8", cpu_threads=threads, local_files_only=True)
                segments, _info = model.transcribe(
                    transcribe_input,
                    beam_size=1,
                    condition_on_previous_text=False,
                    vad_filter=True,
                    vad_parameters=dict(min_silence_duration_ms=500),
                    no_speech_threshold=0.6
                )
                res = list(segments)
                print(f"✅ Transcrição concluída com sucesso com {model_name} (threads={threads})!")
                return res
            except Exception as e:
                print(f"⚠️ Falha com modelo '{model_name}' (threads={threads}): {e}")
                last_err = e
            finally:
                if model is not None:
                    del model
                    gc.collect()
        raise RuntimeError(f"Não foi possível transcrever com nenhum modelo local: {last_err}")
    finally:
        if temp_whisper_wav and os.path.exists(temp_whisper_wav):
            os.remove(temp_whisper_wav)

def build_ass_events(segments, duration_sec, pod_num, mode="horizontal"):
    """
    Constrói o bloco [Events] do arquivo ASS.
    mode: "horizontal" → branding top-left, legendas center-screen (Alignment=5)
          "vertical"   → branding top-center, legendas center-screen (Alignment=5)
    """
    max_t = to_ass_time(duration_sec)

    if mode == "vertical":
        # Branding: Alignment=8 (top-center, FontSize=56, MarginV=140 para safe zone de Reels/Shorts/TikTok)
        # Subtitle:  Alignment=5 (center-screen, posição de destaque para Reels/Shorts)
        header = f"""[Script Info]
ScriptType: v4.00+
PlayResX: 1080
PlayResY: 1920
ScaledBorderAndShadow: yes

[V4+ Styles]
Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding
Style: Branding,Arial,56,&H00FFFFFF,&H000000FF,&H00000000,&H80000000,-1,0,0,0,100,100,1,0,3,10,0,8,30,30,140,1
Style: Subtitle,Arial,90,&H00FFFFFF,&H000000FF,&H00000000,&H80000000,-1,0,0,0,100,100,0,0,1,3.5,2,5,40,40,0,1

[Events]
Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text
"""
        branding_line = f"Dialogue: 0,0:00:00.00,{max_t},Branding,,0,0,0,,POD #{pod_num}   |   CARLOS DE ALCANTARA"
    else:
        # Horizontal (YouTube 16:9): Branding FontSize=44 (100% maior que os 22 originais), Subtitle Alignment=5
        header = f"""[Script Info]
ScriptType: v4.00+
PlayResX: 1920
PlayResY: 1080
ScaledBorderAndShadow: yes

[V4+ Styles]
Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding
Style: Branding,Arial,44,&H00FFFFFF,&H000000FF,&H00000000,&H80000000,-1,0,0,0,100,100,1,0,3,10,0,7,45,45,40,1
Style: Subtitle,Arial,90,&H00FFFFFF,&H000000FF,&H00000000,&H80000000,-1,0,0,0,100,100,0,0,1,3.5,2,5,60,60,0,1

[Events]
Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text
"""
        branding_line = f"Dialogue: 0,0:00:00.00,{max_t},Branding,,0,0,0,,POD #{pod_num}   |   CARLOS DE ALCANTARA"

    events = [branding_line]

    for seg in segments:
        text = seg.text.strip()
        if "bill of the day" in text.lower():
            text = re.sub(r'bill of the day', 'Pill of the Day', text, flags=re.IGNORECASE)

        words = text.split()
        if not words:
            continue

        total_duration = seg.end - seg.start
        chunk_size = 5
        word_chunks = [words[i:i + chunk_size] for i in range(0, len(words), chunk_size)]
        time_per_word = total_duration / max(len(words), 1)

        curr_t = seg.start
        for wc in word_chunks:
            chunk_text = " ".join(wc)
            chunk_dur = len(wc) * time_per_word
            s_str = to_ass_time(curr_t)
            e_str = to_ass_time(curr_t + chunk_dur)
            events.append(f"Dialogue: 1,{s_str},{e_str},Subtitle,,0,0,0,,{chunk_text}")
            curr_t += chunk_dur

    return header + "\n".join(events) + "\n"

def write_ass(content, path):
    with open(path, "w", encoding="utf-8") as f:
        f.write(content)

def download_background(youtube_url, temp_dir):
    if os.path.isfile(youtube_url):
        print(f"📁 [2/5] Usando vídeo de fundo local: {youtube_url}")
        return youtube_url
    print(f"📥 [2/5] Baixando vídeo de fundo ({youtube_url})...")
    bg_path = os.path.join(temp_dir, "bg_video.mp4")
    # Usamos um template sem extensão fixa para que o yt-dlp possa baixar
    # vídeo e áudio separadamente (formato DASH) e mesclá-los internamente via ffmpeg.
    # IMPORTANTE: NÃO usar --extractor-args com cliente android/ios pois o YouTube
    # ativa o experimento SABR nesses clientes, bloqueando formatos DASH e forçando
    # fallback para o formato combinado 360p (formato 18). O cliente padrão (visionOS/web)
    # tem acesso completo a todos os formatos DASH, incluindo 1080p+.
    # Seletor de formato: prefere H.264 SDR MP4 1080p (compatibilidade máxima) + áudio M4A.
    bg_template = os.path.join(temp_dir, "bg_video.%(ext)s")
    cmd = [
        sys.executable, "-m", "yt_dlp",
        "-f", (
            "bestvideo[ext=mp4][height<=1080][dynamic_range=SDR][vcodec^=avc1]+bestaudio[ext=m4a]"
            "/bestvideo[ext=mp4][height<=1080][dynamic_range=SDR]+bestaudio[ext=m4a]"
            "/bestvideo[height<=1080][dynamic_range=SDR]+bestaudio"
            "/bestvideo[ext=mp4][height<=1080]+bestaudio[ext=m4a]"
            "/bestvideo[ext=mp4][height<=1080]+bestaudio"
            "/bestvideo[height<=1080]+bestaudio"
            "/best[height<=1080]"
        ),
        "--merge-output-format", "mp4",
        "-o", bg_template,
        "--force-overwrites",
        youtube_url
    ]
    subprocess.run(cmd, check=True)

    # Após o merge o arquivo final sempre termina em .mp4
    if not os.path.exists(bg_path):
        # Fallback: procura qualquer bg_video.* gerado
        candidates = [
            f for f in os.listdir(temp_dir)
            if f.startswith("bg_video") and f.endswith(".mp4")
        ]
        if candidates:
            os.replace(os.path.join(temp_dir, candidates[0]), bg_path)
        else:
            raise FileNotFoundError(
                f"Vídeo de fundo não encontrado em {temp_dir} após o download. "
                "Verifique se o yt-dlp tem o ffmpeg disponível para merge."
            )
    return bg_path

def destutter_pcm(audio, sample_rate=48000):
    """
    Detecta e suaviza cirurgicamente dois tipos de engasgos de origem presentes em
    gravações do WhatsApp/Android/Bluetooth, preservando 100% da fala real:
      1. Rajadas de alta frequência / wakeup AGC pós-silêncio (picos >= 0.85 ou
         saltos amostra-a-amostra >= 0.42 com alta razão HF >= 0.35), que não
         ocorrem em vogais ou fricativas naturais.
      2. Frames congelados/repetidos de 20 ms em janela deslizante de 10 ms
         (sim >= 0.985 junto a pausas de silêncio — artefato de Opus PLC/DTX).
    """
    if np is None or len(audio) < sample_rate // 10:
        return audio

    bin_sz = int(sample_rate * 0.010)  # janelas de 10 ms (480 amostras @ 48 kHz)
    nb = len(audio) // bin_sz
    if nb < 6:
        return audio

    bins = audio[:nb * bin_sz].reshape(nb, bin_sz)
    b_rms = np.sqrt(np.mean(bins * bins, axis=1))
    b_max = np.max(np.abs(bins), axis=1)
    diffs = np.diff(bins, axis=1)
    b_jmp = np.max(np.abs(diffs), axis=1)
    b_hf = np.sqrt(np.mean(diffs * diffs, axis=1)) / (b_rms + 1e-6)

    mask = np.zeros(nb, dtype=bool)

    # 1) Rajadas HF / saltos bruscos de wakeup AGC (consoantes reais têm b_jmp < 0.35)
    bad_hf = (b_jmp >= 0.42) & ((b_max >= 0.85) | (b_hf >= 0.35))
    for idx in np.where(bad_hf)[0]:
        prev_quiet = np.min(b_rms[max(0, idx - 12):idx]) < 0.025 if idx > 0 else True
        next_quiet = np.min(b_rms[idx + 1:min(nb, idx + 12)]) < 0.025 if idx + 1 < nb else True
        if prev_quiet or next_quiet or b_jmp[idx] >= 0.55 or b_hf[idx] >= 0.35:
            l = idx
            while l > 0 and b_rms[l - 1] > 0.004 and (b_hf[l - 1] >= 0.18 or b_jmp[l - 1] >= 0.30) and (idx - l) < 12:
                l -= 1
            r = idx
            while r + 1 < nb and b_rms[r + 1] > 0.004 and (b_hf[r + 1] >= 0.18 or b_jmp[r + 1] >= 0.30) and (r - idx) < 12:
                r += 1
            mask[l:r + 1] = True

    # 2) Frames repetidos de 20 ms em janela deslizante (passo de 10 ms)
    step20 = bin_sz * 2
    norm_thresh = 0.03 * np.sqrt(step20)
    for k in range(0, nb - 3):
        b1 = audio[k * bin_sz:k * bin_sz + step20]
        b2 = audio[(k + 2) * bin_sz:(k + 2) * bin_sz + step20]
        n1 = float(np.linalg.norm(b1))
        n2 = float(np.linalg.norm(b2))
        if n1 > norm_thresh and n2 > norm_thresh:
            sim = float(np.dot(b1, b2) / (n1 * n2))
            if sim >= 0.985:
                prev_min = float(np.min(b_rms[max(0, k - 8):k])) if k > 0 else 0.0
                next_min = float(np.min(b_rms[k + 4:min(nb, k + 12)])) if k + 4 < nb else 0.0
                pk = float(max(np.max(np.abs(b1)), np.max(np.abs(b2))))
                isolated = (prev_min < 0.015 and next_min < 0.015 and pk >= 0.15)
                boundary_stutter = (prev_min < 0.015 or next_min < 0.015) and ((sim >= 0.992 and pk >= 0.25) or pk >= 0.60)
                if isolated or boundary_stutter:
                    mask[k:k + 4] = True

    out = audio if audio.flags.writeable else audio.copy()
    cleaned_runs = 0
    fade_len = int(sample_rate * 0.005)
    i = 0
    while i < nb:
        if mask[i]:
            j = i
            while j + 1 < nb and (mask[j + 1] or (j + 2 < nb and mask[j + 2])):
                j += 1
            s_idx = max(0, i * bin_sz - fade_len)
            e_idx = min(len(out), (j + 1) * bin_sz + fade_len)
            fade = min(fade_len, (e_idx - s_idx) // 3)
            env = np.full(e_idx - s_idx, 0.01, dtype=np.float32)
            if fade > 0:
                t_in = 0.5 * (1.0 + np.cos(np.linspace(0.0, np.pi, fade, dtype=np.float32)))
                t_out = 0.5 * (1.0 - np.cos(np.linspace(0.0, np.pi, fade, dtype=np.float32)))
                env[:fade] = 0.01 + 0.99 * t_in
                env[-fade:] = 0.01 + 0.99 * t_out
            out[s_idx:e_idx] *= env
            cleaned_runs += 1
            i = j + 1
        else:
            i += 1

    if cleaned_runs:
        print(f"   🧹 De-stutter/de-burst: {cleaned_runs} engasgo(s) de origem suavizado(s)")
    return out


def prepare_clean_audio(audio_path, clean_wav_path, speed=1.0):
    """
    Executa a restauração acústica completa em 1 passo (gerando WAV float32 limpo):
      1. Decodificação obrigatória via `-c:a libopus` para arquivos Opus/WhatsApp
         (o decoder `opus` nativo embutido do FFmpeg corrompe pacotes DTX/120 ms,
         inventando picos >+4 dBFS e frames congelados que geravam os engasgos!)
      2. De-stutter/de-burst cirúrgico Python (rede de proteção caso a gravação original traga falhas)
      3. adeclip=threshold=10 (limiar real para reconstruir eventuais topos clipados)
      4. highpass=85Hz / lowpass=12000Hz (corta batidas graves e chiado estático)
      5. atempo=speed (acelera sobre sinal limpo)
      6. alimiter=limit=0.50:attack=5:release=80 (-6.02 dBFS) APÓS o atempo, garantindo
         headroom natural para o loudnorm operar estritamente em modo LINEAR.
    """
    print("🛠️  [2.2/5] Decodificando (libopus) e preparando áudio limpo...")
    codec = get_audio_codec(audio_path)
    raw_cmd = ["ffmpeg", "-v", "error"]
    if codec == "opus":
        raw_cmd += ["-c:a", "libopus"]
    raw_cmd += ["-i", audio_path, "-f", "f32le", "-ac", "1", "-ar", "48000", "pipe:1"]
    raw_bytes = subprocess.run(raw_cmd, capture_output=True, check=True).stdout

    if np is not None:
        pcm = np.frombuffer(raw_bytes, dtype=np.float32).copy()
        pcm = destutter_pcm(pcm, sample_rate=48000)
        input_bytes = pcm.tobytes()
    else:
        input_bytes = raw_bytes

    chain = [
        "adeclip=threshold=10",
        "highpass=f=85",
        "lowpass=f=12000",
    ]
    if speed != 1.0:
        chain.append(f"atempo={speed}")
    chain.append("alimiter=limit=0.50:attack=5:release=80:level=disabled")

    ff_cmd = [
        "ffmpeg", "-y", "-v", "error",
        "-f", "f32le", "-ar", "48000", "-ac", "1", "-i", "pipe:0",
        "-af", ",".join(chain),
        "-c:a", "pcm_f32le",
        str(clean_wav_path)
    ]
    res = subprocess.run(ff_cmd, input=input_bytes, capture_output=True)
    if res.returncode != 0:
        raise RuntimeError(f"Falha ao preparar áudio limpo: {res.stderr.decode(errors='ignore')}")
    return str(clean_wav_path)


def measure_loudnorm(clean_wav_path):
    """
    Passo 1 do loudnorm de dois passes sobre o áudio já restaurado e acelerado.
    Verifica matematicamente se `measured_TP + (-16 - measured_I) <= -1.55` para
    garantir que o Passo 2 execute estritamente em modo LINEAR (nunca Dynamic).
    Se o áudio vier extremamente baixo (onde loudnorm forçaria modo dynamic),
    usa ganho linear estático + alimiter transparente, garantindo 0% de pumping.
    Sempre finaliza com `aresample=48000` para evitar exportação AAC em 96 kHz.
    """
    print("🔬 [2.5/5] Medindo loudness do áudio restaurado (verificação de linearidade)...")
    af_chain = "loudnorm=I=-16:TP=-1.5:LRA=11:print_format=json"

    res = subprocess.run(
        ["ffmpeg", "-i", clean_wav_path, "-af", af_chain, "-f", "null", "-"],
        capture_output=True, text=True
    )
    output = res.stderr
    match = re.search(r'\{[^{}]+\}', output, re.DOTALL)
    if not match:
        print("⚠️  Medição loudnorm falhou — usando ganho estático seguro + limiter.")
        return "volume=2.5dB,alimiter=limit=0.84:attack=3:release=50:level=disabled,aresample=48000"

    stats = json.loads(match.group())
    il = stats.get("input_i", "-20.0")
    itp = stats.get("input_tp", "-7.5")
    ilra = stats.get("input_lra", "3.5")
    ith = stats.get("input_thresh", "-31.0")
    offset = stats.get("target_offset", "0.0")

    needed_gain = -16.0 - float(il)
    projected_tp = float(itp) + needed_gain

    if projected_tp <= -1.55 and float(ilra) <= 11.0:
        audio_filter = (
            f"loudnorm=I=-16:TP=-1.5:LRA=11:linear=true"
            f":measured_I={il}:measured_TP={itp}"
            f":measured_LRA={ilra}:measured_thresh={ith}"
            f":offset={offset}:print_format=none,aresample=48000"
        )
        print(
            f"   📊 Input: {il} LUFS | TP: {itp} dBTP | LRA: {ilra} LU "
            f"(proj TP: {projected_tp:+.2f} dBTP) → normalização LINEAR confirmada @ 48 kHz"
        )
    else:
        audio_filter = (
            f"volume={needed_gain:.2f}dB,"
            f"alimiter=limit=0.84:attack=3:release=50:level=disabled,aresample=48000"
        )
        print(
            f"   📊 Input baixo ({il} LUFS, proj TP: {projected_tp:+.2f} dBTP) → "
            f"ganho estático linear (+{needed_gain:.2f} dB) + true-peak limiter @ 48 kHz (zero dynamic)"
        )

    return audio_filter


def _render_video(bg_path, clean_audio_path, ass_path, duration_sec, output_file, speed=1.0, bg_speed=None, audio_filter=None, crop_vertical=False):
    """Helper compartilhado de renderização FFmpeg para horizontal (16:9) e vertical (9:16)."""
    ass_clean = ass_path.replace("\\", "/").replace(":", "\\:")
    target_duration = duration_sec / speed
    effective_bg_speed = bg_speed if bg_speed is not None else speed
    af = audio_filter or "loudnorm=I=-16:TP=-1.5:LRA=11,aresample=48000"

    v_prefix = "crop=ih*9/16:ih,scale=1080:1920,setsar=1," if crop_vertical else "setsar=1,"
    bg_rel_speed = effective_bg_speed / speed
    if abs(bg_rel_speed - 1.0) > 1e-4:
        v_prefix += f"setpts=PTS/{bg_rel_speed:.6f},"
    pts_suffix = f",setpts=PTS/{speed}" if speed != 1.0 else ""
    sdr_clean = (
        ",fps=30,setparams=color_primaries=bt709:color_trc=bt709:colorspace=bt709"
        ",sidedata=mode=delete:type=MASTERING_DISPLAY_METADATA"
        ",sidedata=mode=delete:type=CONTENT_LIGHT_LEVEL"
        ",sidedata=mode=delete:type=DYNAMIC_HDR_PLUS"
        ",sidedata=mode=delete:type=DOVI_RPU_BUFFER"
        ",sidedata=mode=delete:type=DOVI_METADATA"
    )
    filter_complex = f"[0:v]{v_prefix}subtitles={ass_clean}{pts_suffix}{sdr_clean}[v];[1:a]{af}[a]"

    cmd = [
        "ffmpeg", "-y",
        "-i", bg_path,
        "-i", clean_audio_path,
        "-t", str(target_duration),
        "-filter_complex", filter_complex,
        "-map", "[v]",
        "-map", "[a]",
        "-c:v", "libx264",
        "-pix_fmt", "yuv420p",
        "-profile:v", "high",
        "-level:v", "4.0",
        "-colorspace", "bt709",
        "-color_primaries", "bt709",
        "-color_trc", "bt709",
        "-preset", "veryfast",
        "-x264-params", "threads=6:rc-lookahead=10",
        "-crf", "24",
        "-movflags", "+faststart",
        "-c:a", "aac",
        "-b:a", "128k",
        str(output_file)
    ]
    subprocess.run(cmd, check=True)


def render_horizontal(bg_path, clean_audio_path, ass_path, duration_sec, output_file, speed=1.0, bg_speed=None, audio_filter=None):
    """Renderiza o vídeo horizontal 16:9 (1920x1080) para YouTube."""
    print(f"🎬 [3/5] Renderizando vídeo HORIZONTAL 16:9 (áudio: {speed}x, vídeo: {bg_speed or speed}x)...")
    _render_video(bg_path, clean_audio_path, ass_path, duration_sec, output_file, speed=speed, bg_speed=bg_speed, audio_filter=audio_filter, crop_vertical=False)
    print(f"✅ Horizontal exportado: {output_file}")


def render_vertical(bg_path, clean_audio_path, ass_path, duration_sec, output_file, speed=1.0, bg_speed=None, audio_filter=None):
    """Renderiza o vídeo vertical 9:16 (1080x1920) para Reels / Shorts / TikTok."""
    print(f"📱 [4/5] Renderizando vídeo VERTICAL 9:16 (áudio: {speed}x, vídeo: {bg_speed or speed}x)...")
    _render_video(bg_path, clean_audio_path, ass_path, duration_sec, output_file, speed=speed, bg_speed=bg_speed, audio_filter=audio_filter, crop_vertical=True)
    print(f"✅ Vertical exportado: {output_file}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description="Automação Pod -> Vídeo YouTube + Reels/Shorts")
    parser.add_argument("--pod", type=int, required=True, help="Número do episódio (ex: 1, 2, 3...)")
    parser.add_argument("--audio", help="Caminho local do áudio (padrão: scratch/pod_test/pod_X.ogg)")
    parser.add_argument("--url", required=True, help="URL do vídeo Creative Commons do YouTube")
    parser.add_argument("--output", help="Caminho customizado para o vídeo horizontal (padrão: ~/Downloads/podX.mp4)")
    parser.add_argument("--speed", type=float, default=1.2,
                        help="Fator de aceleração do vídeo (ex: 1.2 = 20%% mais rápido). Padrão: 1.2 (otimizado para retenção)")
    parser.add_argument("--bg-speed", type=float, default=None,
                        help="Fator de aceleração exclusivo do vídeo de fundo (padrão: igual ao --speed)")

    args = parser.parse_args()

    # --- Resolve áudio ---
    audio_file = args.audio if args.audio else f"scratch/pod_test/pod_{args.pod}.ogg"
    if not os.path.exists(audio_file):
        print(f"❌ Erro: Arquivo de áudio não encontrado em '{audio_file}'.")
        sys.exit(1)

    # --- Resolve destinos de saída ---
    downloads_folder = get_downloads_dir()
    final_h = Path(args.output) if args.output else downloads_folder / f"pod{args.pod}.mp4"
    final_v = downloads_folder / f"pod{args.pod}v.mp4"

    # --- Diretório temporário ---
    temp_dir = Path("scratch/pod_test")
    temp_dir.mkdir(parents=True, exist_ok=True)

    # --- Pipeline ---
    dur = get_audio_duration(audio_file)
    ass_h_path = str(temp_dir / f"subtitles_pod{args.pod}_h.ass")
    ass_v_path = str(temp_dir / f"subtitles_pod{args.pod}_v.ass")

    if os.path.exists(ass_h_path) and os.path.exists(ass_v_path):
        print(f"ℹ️ Arquivos ASS já encontrados em cache ({ass_h_path}, {ass_v_path}). Pulando transcrição...")
    else:
        segments = transcribe_audio(audio_file)
        write_ass(build_ass_events(segments, dur, args.pod, mode="horizontal"), ass_h_path)
        write_ass(build_ass_events(segments, dur, args.pod, mode="vertical"), ass_v_path)
        print(f"✅ [2/5] Arquivos ASS gerados: horizontal + vertical")

    # Baixa o vídeo de fundo (compartilhado entre os dois renders)
    bg = download_background(args.url, str(temp_dir))

    speed = args.speed
    if speed != 1.0:
        print(f"⚡ Aceleração ativa: {speed}x (legenda queimada primeiro, depois frames acelerados)")

    clean_wav_path = str(temp_dir / f"pod_{args.pod}_clean.wav")
    try:
        # 1) De-stutter + restauração acústica + compressão + atempo + limiter pós-WSOLA
        prepare_clean_audio(audio_file, clean_wav_path, speed=speed)

        # 2) Pré-análise de loudness com trava anti-dynamic + reamostragem 48 kHz
        af_final = measure_loudnorm(clean_wav_path)

        # 3) Renderiza ambos usando o áudio limpo já pré-acelerado
        render_horizontal(bg, clean_wav_path, ass_h_path, dur, final_h, speed=speed, bg_speed=args.bg_speed, audio_filter=af_final)
        render_vertical(bg, clean_wav_path, ass_v_path, dur, final_v, speed=speed, bg_speed=args.bg_speed, audio_filter=af_final)
    finally:
        if os.path.exists(clean_wav_path):
            os.remove(clean_wav_path)

    duration_final = dur / speed
    print()
    print("=" * 60)
    print(f"🎉 [5/5] PIPELINE CONCLUÍDO!")
    print(f"   📺 YouTube (16:9):         {final_h}")
    print(f"   📱 Reels/Shorts (9:16):    {final_v}")
    if speed != 1.0:
        print(f"   ⚡ Velocidade:              {speed}x  ({dur:.0f}s → {duration_final:.0f}s)")
    print("=" * 60)

