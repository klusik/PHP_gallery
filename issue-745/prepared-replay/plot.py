"""Plot the matched #745 controls and the independent final runtime replay."""

import json
from pathlib import Path

import matplotlib

matplotlib.use('Agg')
import matplotlib.pyplot as plt

root = Path(__file__).resolve().parent
matched = json.loads((root.parent / 'matched.json').read_text())
verified = json.loads((root / 'summary.json').read_text())
scenarios = {
    'near-complete-reverse': 'Near-complete reversal',
    'preload-overlap': 'Competing preload',
    'foreground-solo': 'Foreground alone',
    'nearby-tail-overlap': 'Retained short tail',
    '250-cold': '250 ms cold',
    '250-warm': '250 ms warm',
}
series = (
    ('Before', '#98552e', -0.25, {key: value.get('before') for key, value in matched.items()}),
    ('After, full matrix', '#8eb8c7', 0, {key: value.get('after') for key, value in matched.items()}),
    ('After, prepared runtime', '#17546c', 0.25, verified),
)
for file, metric, scale, unit in (
    ('transfer-bytes.png', 'bytes', 1e6, 'Original response body written (MB)'),
    ('foreground-latency.png', 'stopToFull', 1, 'Last selection to first visible original (ms)'),
):
    figure, axis = plt.subplots(figsize=(11.2, 5.2), layout='constrained')
    for label, color, shift, data in series:
        for index, key in enumerate(scenarios):
            if data.get(key) is None:
                continue
            value = data[key][metric] / scale
            axis.barh(index + shift, value, height=0.23, color=color, label=label if index == 0 else '')
            padding = 0.13 if scale > 1 else 20
            axis.text(value + padding, index + shift, f'{value:.2f}' if scale > 1 else f'{value:.0f}',
                      va='center', fontsize=8)
    axis.set(yticks=range(len(scenarios)), yticklabels=scenarios.values(), xlabel=unit)
    axis.invert_yaxis()
    axis.margins(x=0.12)
    axis.grid(axis='x', alpha=0.2)
    axis.legend(loc='lower right')
    figure.savefig(root / file, dpi=150)
    plt.close(figure)
