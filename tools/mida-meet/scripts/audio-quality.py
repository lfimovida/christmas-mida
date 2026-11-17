"""Offline audio measurements and reversible candidates. Requires NumPy + local FFmpeg.
Never loads credentials, contacts a provider, edits a meeting or promotes a candidate.
"""
import argparse, hashlib, html, json, math, pathlib, re, shutil, subprocess, wave
import numpy as np

RATE = 16000

def sha(file):
    return hashlib.sha256(pathlib.Path(file).read_bytes()).hexdigest()

def db(value):
    return float(20 * np.log10(max(float(value), 1e-12)))

def decode(ffmpeg, file):
    result = subprocess.run([str(ffmpeg), '-nostdin', '-v', 'error', '-protocol_whitelist', 'file,pipe',
        '-i', str(file), '-t', '3601', '-map', '0:a:0', '-vn', '-ac', '1', '-ar', str(RATE),
        '-f', 'f32le', 'pipe:1'], capture_output=True, timeout=120)
    if result.returncode: raise ValueError('AUDIO_DECODE_FAILED')
    samples = np.frombuffer(result.stdout, dtype='<f4').astype(np.float64)
    if not len(samples) or len(samples) > 3600 * RATE or not np.isfinite(samples).all(): raise ValueError('AUDIO_LIMIT_OR_DATA_INVALID')
    return samples

def runs(mask, step, minimum=.3):
    edges = np.diff(np.r_[False, mask, False].astype(int))
    return [{'start':round(a*step,3),'end':round(b*step,3),'seconds':round((b-a)*step,3)}
        for a,b in zip(np.where(edges==1)[0],np.where(edges==-1)[0]) if (b-a)*step>=minimum]

def measure(x):
    frame = RATE//50
    padded = np.pad(x,(0,(-len(x))%frame))
    rms = np.sqrt(np.mean(padded.reshape(-1,frame)**2,axis=1))
    levels=20*np.log10(np.maximum(rms,1e-12))
    active=levels>-45
    quiet=rms[(levels<-45)&(levels>-100)]
    spectral=np.zeros(513)
    indices=np.arange(0,max(1,len(x)-1024),512)
    for start in indices:
        block=x[start:start+1024]
        if len(block)==1024 and db(np.sqrt(np.mean(block**2)))>-45:
            spectral+=np.abs(np.fft.rfft(block*np.hanning(1024)))**2
    frequencies=np.fft.rfftfreq(1024,1/RATE)
    total=max(float(spectral.sum()),1e-24)
    return {'durationSeconds':round(len(x)/RATE,4),'analysisRateHz':RATE,'analysisChannels':1,
        'rmsDbfs':round(db(np.sqrt(np.mean(x*x))),2),'samplePeakDbfs':round(db(np.max(np.abs(x))),2),
        'nearFullScaleSamplePercent':round(float(np.mean(np.abs(x)>=.999))*100,6),
        'levelActiveSecondsAtMinus45Dbfs':round(float(active.sum())/50,2),
        'activeRmsDbfs':round(db(np.sqrt(np.mean(rms[active]**2))),2) if active.any() else None,
        'quietNonzeroRmsDbfs':round(db(np.sqrt(np.mean(quiet**2))),2) if len(quiet) else None,
        'belowMinus50DbfsPercent':round(float(np.mean(levels<-50))*100,2),
        'belowMinus40DbfsPercent':round(float(np.mean(levels<-40))*100,2),
        'digitalZeroSamplePercent':round(float(np.mean(np.abs(x)<1e-8))*100,2),
        'lowLevelIntervalsMinus45Dbfs':[{**r,'end':min(r['end'],round(len(x)/RATE,4)),
            'seconds':round(min(r['end'],len(x)/RATE)-r['start'],4)} for r in runs(~active,.02)],
        'digitalZeroRuns':runs(np.abs(x)<1e-8,1/RATE,.1),
        'activeSpectrumPercent':{label:round(float(spectral[(frequencies>=lo)&(frequencies<hi)].sum())/total*100,2)
            for label,lo,hi in [('below80Hz',0,80),('speechBand80to4000Hz',80,4000),('above4000Hz',4000,8001)]},
        'envelopeDbfs':[round(float(v),2) for v in levels[::5]],
        'caveats':['Level thresholds are not a speech recognizer or true VAD.',
            'Quiet frames after Zoom noise suppression are not a calibrated noise or SNR measurement.',
            'Decoded MP3 near-full-scale samples do not prove or exclude microphone ADC clipping.',
            'A mixed recording alone cannot prove missing words, packet loss or their origin.']}

def loudness(ffmpeg,file):
    result=subprocess.run([str(ffmpeg),'-nostdin','-hide_banner','-protocol_whitelist','file,pipe','-i',str(file),
        '-af','loudnorm=I=-23:TP=-1:LRA=7:print_format=json','-f','null','-'],capture_output=True,text=True,timeout=120)
    match=re.search(r'\{\s*"input_i".*?\}',result.stderr,re.S)
    if result.returncode or not match:return {'status':'UNAVAILABLE'}
    data=json.loads(match.group())
    def finite(key):
        value=float(data[key]);return value if math.isfinite(value) else None
    return {'integratedLufs':finite('input_i'),'truePeakDbtp':finite('input_tp'),'loudnessRangeLu':finite('input_lra')}

def write_pcm(file,samples):
    with wave.open(str(file),'wb') as stream:
        stream.setnchannels(1);stream.setsampwidth(2);stream.setframerate(RATE)
        stream.writeframes(np.rint(np.clip(samples,-1,32767/32768)*32768).astype('<i2').tobytes())

def aligned_comparison(x,y):
    if not np.std(x) or not np.std(y):return {'lagSeconds':None,'alignedWaveformCorrelation':None,'timeAlignmentPreserved':None}
    size=1<<((len(x)+len(y)-1).bit_length())
    correlation=np.fft.irfft(np.fft.rfft(y,size)*np.conj(np.fft.rfft(x,size)),size)
    limit=min(RATE//10,len(x)-1,len(y)-1)
    lags=np.arange(-limit,limit+1)
    lag=int(lags[np.argmax(correlation[lags%size])])
    a=x[max(0,-lag):min(len(x),len(y)-lag)]
    b=y[max(0,lag):min(len(y),len(x)+lag)]
    return {'lagSeconds':lag/RATE,'alignedWaveformCorrelation':round(float(np.corrcoef(a,b)[0,1]),6),
        'timeAlignmentPreserved':lag==0}

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--input',required=True,type=pathlib.Path)
    parser.add_argument('--ffmpeg',required=True,type=pathlib.Path)
    parser.add_argument('--output',required=True,type=pathlib.Path)
    parser.add_argument('--denoise-candidate',action='store_true',help='Experimental candidate only; never selected automatically')
    args=parser.parse_args()
    source=args.input.resolve(strict=True);ffmpeg=args.ffmpeg.resolve(strict=True);out=args.output.resolve()
    if not source.is_file() or source.suffix.lower() not in ['.mp3','.wav','.flac','.m4a','.ogg'] or source.stat().st_size>200*1024*1024 or out.exists():raise ValueError('REFUSE_INVALID_INPUT_OR_EXISTING_OUTPUT')
    original_hash=sha(source)
    x=decode(ffmpeg,source);before=measure(x)
    out.mkdir(parents=True,exist_ok=False)
    original_name='original'+source.suffix.lower()
    shutil.copyfile(source,out/original_name)
    write_pcm(out/'baseline.wav',x)
    # Constant gain: no compressor, gate, limiter, trimming or time stretching.
    # Speech-level RMS target is an explicit experiment, not an asserted STT optimum.
    peak=before['samplePeakDbfs'];active=before['activeRmsDbfs']
    gain=min(12.,-1.-peak,-23.-active) if active is not None else 0.
    if abs(gain)<.5:gain=0.
    candidate=x*10**(gain/20)
    write_pcm(out/'normalized.wav',candidate)
    variants={'baseline':{'file':'baseline.wav','metrics':measure(decode(ffmpeg,out/'baseline.wav'))},
        'normalized':{'file':'normalized.wav','gainDb':round(gain,3),'metrics':measure(decode(ffmpeg,out/'normalized.wav'))}}
    if args.denoise_candidate:
        result=subprocess.run([str(ffmpeg),'-nostdin','-v','error','-protocol_whitelist','file,pipe','-i',str(out/'baseline.wav'),
            '-af','afftdn=nr=6:nf=-50:tn=1','-acodec','pcm_s16le',str(out/'denoise-experimental.wav')],capture_output=True,timeout=120)
        if result.returncode:raise ValueError('DENOISE_CANDIDATE_FAILED')
        variants['denoiseExperimental']={'file':'denoise-experimental.wav','filter':'afftdn=nr=6:nf=-50:tn=1',
            'promotion':'NOT_APPROVED_REQUIRES_LISTENING_AND_SAME_MODEL_WER_TEST',
            'metrics':measure(decode(ffmpeg,out/'denoise-experimental.wav'))}
    for variant in variants.values():
        y=decode(ffmpeg,out/variant['file'])
        variant['sha256']=sha(out/variant['file'])
        variant['sameDuration']=len(y)==len(x)
        variant['waveformCorrelation']=round(float(np.corrcoef(x,y)[0,1]),6) if np.std(x)>0 and np.std(y)>0 else None
        if len(y)!=len(x):raise ValueError('CANDIDATE_CHANGED_DURATION')
        variant.update(aligned_comparison(x,y))
    version=subprocess.run([str(ffmpeg),'-version'],capture_output=True,text=True,check=True).stdout.splitlines()[0]
    report={'schema':'mida-audio-quality-v1','sourceSha256':original_hash,'sourceBytes':source.stat().st_size,
        'originalPreserved':sha(source)==original_hash,'ffmpeg':version,'original':before,'loudness':loudness(ffmpeg,source),
        'variants':variants,'selectedForProduction':'original','sttCalls':0,
        'normalization':'16 kHz mono PCM, constant gain towards -23 dBFS active RMS, max +12 dB, sample peak <= -1 dBFS; no trimming',
        'denoisePolicy':'Off by default. A quieter signal is not proof of better speech recognition. No candidate is promoted without A/B WER and listening.',
        'speechLossAssessment':'NOT_PROVABLE_FROM_SINGLE_MIX; compare human reference and aligned transcripts'}
    (out/'metrics.json').write_text(json.dumps(report,indent=2,ensure_ascii=False),encoding='utf8')
    payload=json.dumps(report,ensure_ascii=False).replace('<','\\u003c')
    cards=''.join(f'<article><h2>{html.escape(name)}</h2><audio controls preload="metadata" src="{v["file"]}"></audio><p>SHA-256: <code>{v["sha256"]}</code></p></article>' for name,v in variants.items())
    page='''<!doctype html><html lang="pt"><meta charset="utf-8"><title>MIDA — comparação de áudio local</title>
<style>body{font:16px system-ui;max-width:1100px;margin:35px auto;padding:0 20px;color:#172b3a}article{border:1px solid #ccd8df;padding:16px;margin:15px 0}audio{width:100%}code{font-size:12px;word-break:break-all}canvas{width:100%;border:1px solid #ddd}table{border-collapse:collapse;width:100%}td,th{padding:9px;border:1px solid #ddd;text-align:left}</style>
<h1>Comparação local — original preservado</h1><p>Sem rede, sem STT ou LLM. A normalização não recupera palavras perdidas. Redução de ruído não é ativada automaticamente.</p>
<h2>Áudio original</h2><audio controls preload="metadata" src="'''+original_name+'''"></audio>'''+cards+'''
<h2>Envelope RMS do original — cada ponto representa 20 ms, amostrado a cada 100 ms</h2><canvas id="plot" width="1100" height="250"></canvas>
<p>Escala de 0 a -100 dBFS. O limiar -45 dBFS mede energia, não distingue fala de ruído. A duração e o silêncio são preservados.</p><table id="metrics"></table>
<script>const data='''+payload+''';const c=document.getElementById('plot'),g=c.getContext('2d');g.strokeStyle='#24795e';g.beginPath();data.original.envelopeDbfs.forEach((v,i)=>{const x=i/(data.original.envelopeDbfs.length-1)*c.width,y=Math.min(100,Math.max(0,-v))/100*c.height;i?g.lineTo(x,y):g.moveTo(x,y)});g.stroke();document.getElementById('metrics').innerHTML='<tr><th>Métrica</th><th>Original</th><th>Normalizado</th></tr>'+['durationSeconds','rmsDbfs','activeRmsDbfs','samplePeakDbfs','nearFullScaleSamplePercent','belowMinus50DbfsPercent'].map(k=>'<tr><td>'+k+'</td><td>'+data.original[k]+'</td><td>'+data.variants.normalized.metrics[k]+'</td></tr>').join('');</script></html>'''
    (out/'index.html').write_text(page,encoding='utf8')
    print(json.dumps({k:v for k,v in report.items() if k not in ['original','variants']},ensure_ascii=False))
    print(json.dumps({'original':{k:v for k,v in before.items() if k not in ['envelopeDbfs','digitalZeroRuns','lowLevelIntervalsMinus45Dbfs','caveats']},
        'normalizedGainDb':round(gain,3)},ensure_ascii=False))

if __name__=='__main__':
    try:main()
    except Exception as error:
        # No raw decoder logs, paths or provider data in error output.
        print(json.dumps({'error':type(error).__name__,'result':'AUDIO_QUALITY_FAILED'}));raise SystemExit(1)
