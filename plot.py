"""Plot the sampled outgoing opacity around each controlled navigation interrupt."""
from pathlib import Path
import json
import sys
import matplotlib
matplotlib.use('Agg')
import matplotlib.pyplot as plt

root = Path(sys.argv[1])
target = Path(sys.argv[2])
followup = Path(sys.argv[3]) if len(sys.argv) > 3 else root
entries = (
    ('forward', 'A → B → C (B HDR)'),
    ('reverse', 'A → B → A'),
    ('preview', 'C held at SDR preview'),
    ('promotion', 'B preview → B HDR'),
    ('takeover', 'B original adopted during fade'),
)
if (followup / 'ready-c.json').exists():
    entries += (('ready-c', 'A → B → C (both targets ready)'),)
figure, axes = plt.subplots(len(entries), 1, figsize=(9.5, 1.65*len(entries)),
                           sharex=True, sharey=True, layout='constrained')
for axis, (name, title) in zip(axes, entries):
    folder = followup if name == 'ready-c' else root
    evidence = json.loads((folder / (name + '.json')).read_text())
    t0 = evidence['inputs'][1]['at']
    rows = [row for row in evidence['draws']
            if -220 <= row['at']-t0 <= 290
            and row['stage'] in {'frame', 'before-input', 'after-input'}]
    axis.plot([row['at']-t0 for row in rows], [row['live']['opacity'] for row in rows],
              color='#1f6088', marker='.', markersize=4, linewidth=1.5)
    axis.axvline(0, color='#ad3628', linestyle='--', linewidth=1)
    axis.set(title=title, ylim=(-.015, 1.055), yticks=[0, .5, 1])
    axis.grid(alpha=.22)
axes[-1].set_xlabel('Milliseconds relative to the interrupting navigation')
figure.supylabel('Computed opacity of the live stage')
figure.savefig(target, dpi=145)
