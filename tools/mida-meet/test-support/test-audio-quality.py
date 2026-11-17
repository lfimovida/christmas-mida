"""Real local decoder/candidate tests using known signals; no speech providers."""
import argparse,hashlib,importlib.util,json,pathlib,subprocess,sys,tempfile,unittest,wave
import numpy as np
parser=argparse.ArgumentParser();parser.add_argument('--ffmpeg',required=True);args=parser.parse_args()
script=pathlib.Path(__file__).resolve().parents[1]/'scripts/audio-quality.py'
spec=importlib.util.spec_from_file_location('quality',script);q=importlib.util.module_from_spec(spec);spec.loader.exec_module(q)

class AudioQualityTests(unittest.TestCase):
    def test_known_silence_and_clipping_are_distinguished(self):
        x=np.r_[np.zeros(16000),np.ones(16000)*.9999]
        m=q.measure(x)
        self.assertEqual(m['nearFullScaleSamplePercent'],50)
        self.assertEqual(m['belowMinus50DbfsPercent'],50)
        self.assertEqual(m['lowLevelIntervalsMinus45Dbfs'],[{'start':0.,'end':1.,'seconds':1.}])

    def test_silence_does_not_create_nan(self):
        m=q.measure(np.zeros(3200))
        self.assertIsNone(m['activeRmsDbfs'])
        self.assertEqual(m['levelActiveSecondsAtMinus45Dbfs'],0)
        json.dumps(m,allow_nan=False)

    def test_equal_duration_does_not_hide_filter_latency(self):
        x=np.random.default_rng(7).normal(0,.1,3200)
        y=np.r_[np.zeros(37),x[:-37]]
        comparison=q.aligned_comparison(x,y)
        self.assertEqual(comparison['lagSeconds'],37/16000)
        self.assertFalse(comparison['timeAlignmentPreserved'])
        self.assertEqual(comparison['alignedWaveformCorrelation'],1)

    def test_real_cli_preserves_source_and_timing_and_refuses_overwrite(self):
        with tempfile.TemporaryDirectory(prefix='mida-audio-offline-') as folder:
            root=pathlib.Path(folder);source=root/'fixture.wav';out=root/'result'
            t=np.arange(16000)/16000
            x=np.r_[np.zeros(8000),.012*np.sin(2*np.pi*440*t),np.zeros(8000)]
            q.write_pcm(source,x);before=q.sha(source)
            command=[sys.executable,str(script),'--input',str(source),'--output',str(out),'--ffmpeg',args.ffmpeg,'--denoise-candidate']
            result=subprocess.run(command,capture_output=True,text=True)
            self.assertEqual(result.returncode,0,result.stdout)
            report=json.loads((out/'metrics.json').read_text(encoding='utf8'))
            self.assertEqual(before,q.sha(source));self.assertTrue(report['originalPreserved'])
            self.assertEqual(q.sha(out/'original.wav'),before)
            self.assertEqual(report['selectedForProduction'],'original');self.assertEqual(report['sttCalls'],0)
            self.assertGreater(report['variants']['normalized']['gainDb'],0)
            self.assertTrue(report['variants']['normalized']['timeAlignmentPreserved'])
            for variant in report['variants'].values():
                self.assertTrue(variant['sameDuration']);self.assertEqual(variant['metrics']['durationSeconds'],2)
                self.assertEqual(variant['metrics']['nearFullScaleSamplePercent'],0)
            # Existing results are never replaced, including on accidental rerun.
            sentinel=q.sha(out/'metrics.json')
            self.assertNotEqual(subprocess.run(command,capture_output=True).returncode,0)
            self.assertEqual(sentinel,q.sha(out/'metrics.json'))

unittest.main(argv=[__file__])
