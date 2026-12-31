"""Compare the fixture's sampled outgoing source around the retargeting input."""
from pathlib import Path
import json
import sys
import matplotlib
matplotlib.use('Agg')
import matplotlib.pyplot as plt

before, extra, after, out = map(Path, sys.argv[1:])
cases = {
    'ready-c': 'A → B → C, both originals ready',
    'forward': 'A → B → C, initial forward run',
    'reverse': 'A → B → A',
    'preview': 'A → B → C, C preview while original is held',
    'promotion': 'B preview → B original, then C',
    'takeover': 'B original adopts the provisional cover, then C',
}
figure, axes = plt.subplots(len(cases), 1, figsize=(10, 10.6), sharex=True, sharey=True,
                           layout='constrained')
summary = {}
for axis, (case, name) in zip(axes, cases.items()):
    summary[case] = {}
    for folder, label, color in [(before if case != 'ready-c' else extra, 'Baseline', '#a3432f'),
                                 (after, 'Retarget', '#17627e')]:
        evidence = json.loads((folder / (case + '.json')).read_text())
        t0 = evidence['inputs'][1]['at']
        before_input = [r for r in evidence['draws'] if r['stage'] == 'before-input'][1]
        after_input = [r for r in evidence['draws'] if r['stage'] == 'after-input'][1]
        old = before_input['live']['src']
        def contribution(sample):
            live = sample['live']
            if live and live['src'] == old:
                return live['opacity']
            backing = sample['incoming']
            if backing and backing['src'] == old and live:
                return backing['opacity'] * (1 - live['opacity'])
            return 0
        points = [r for r in evidence['draws'] if -200 <= r['at']-t0 <= 460
                  and r['stage'] in {'frame','before-input','after-input'}]
        first_two = [contribution(r) for r in points if r['at'] > t0 and r['stage'] == 'frame'][:2]
        summary[case][label] = {
            'before': round(contribution(before_input), 6),
            'after': round(contribution(after_input), 6),
            'jump': round(contribution(after_input)-contribution(before_input), 6),
            'early_frames': first_two,
            'fully_opaque_old_first_two': sum(v >= .999 for v in first_two),
        }
        axis.plot([r['at']-t0 for r in points], [contribution(r) for r in points],
                  color=color, label=label, linewidth=1.6)
    axis.axvline(0, color='#242424', linestyle=':', linewidth=1)
    axis.set(title=name, ylim=(-.015, 1.04), yticks=[0, .5, 1])
    axis.grid(alpha=.22)
axes[0].legend(loc='lower left', ncol=2)
axes[-1].set_xlabel('Milliseconds relative to the interrupting navigation')
figure.supylabel('Old stage source contribution (computed opacity)')
figure.savefig(out / 'opacity-before-after.png', dpi=150)
(out / 'opacity-comparison.json').write_text(json.dumps(summary, indent=2))
