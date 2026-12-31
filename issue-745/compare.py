"""Summarize controlled and cadence transfers and plot matched fixtures."""
from pathlib import Path
from urllib.parse import parse_qs, urlsplit
import json
from collections import defaultdict
import matplotlib
matplotlib.use('Agg')
import matplotlib.pyplot as plt

root = Path(__file__).parent
audit = Path('/workspace/scratch/lightbox-audit')
continuity = Path('/workspace/scratch/issue-743-comparison')
def read(path):
    return json.loads(path.read_text())
baseline = read(root / 'baseline-summary.json')
baseline.update({k:v for k,v in read(continuity / 'comparison-summary.json').items() if 'timeline' not in v})
post = read(root / 'comparison-summary.json')
controls = ['near-complete-reverse','preload-overlap','foreground-solo']
cadence = ['250-cold','250-warm','50-cold','50-warm','250-reverse','1000-cold','3000-cold','3000-warm']
folders = {'before-controlled':root/'baseline/lightbox-interrupt-audit',
           'before-cadence':continuity/'hosted/lightbox-interrupt-audit',
           'after':root/'comparison/lightbox-interrupt-audit'}
ledgers = {key:read(path/'transfers.json') for key,path in folders.items()}

def resend(key, case):
    path = folders[key]
    data = read(path/(case+'.json'))
    names = {row['case']: row for row in read(path/'media.json')['cases']}
    media = names[case].get('media',case)
    epoch = data['epoch']
    start = epoch + data['inputs'][0]['at']
    end = epoch + next(row['at'] for row in data['draws'] if row['stage']=='settled')
    attempts = defaultdict(list)
    for row in ledgers[key]:
        query = parse_qs(urlsplit(row['source']).query)
        if query['case'] == [media] and row['start'] <= end and row['end'] >= start:
            attempts[query['photo'][0]].append(row)
    prefix_bytes = 0
    restarts = []
    for photo, rows in attempts.items():
        prior = 0
        for row in rows:
            consumed = min(prior,row['bytes'])
            prefix_bytes += consumed
            if prior or len(rows) > 1:
                restarts.append([photo, round(row['start']-start,1), row['bytes'], row['aborted'], consumed])
            prior = max(prior,row['bytes'])
    return {'repeatedPrefixBytes':prefix_bytes, 'trace':restarts}

joined = {k:{'before':baseline[k], 'after':post[k],
             'beforeRestarts':resend('before-controlled' if k in controls else 'before-cadence',k),
             'afterRestarts':resend('after',k)} for k in controls+cadence}
joined['nearby-tail-overlap']={'after':post['nearby-tail-overlap'],
                               'afterRestarts':resend('after','nearby-tail-overlap')}
(root/'matched.json').write_text(json.dumps(joined,indent=2))

chart_keys = controls + ['nearby-tail-overlap', '250-cold','250-warm','50-cold','250-reverse']
names = ['Near-complete reversal','Competing preload','Foreground alone','Retained short tail',
         '250 ms cold','250 ms warm','50 ms cold','250 ms reversals']
for output, metric, divisor, axis_label in [
    ('transfer-bytes.png','bytes',1e6,'Original response body written (MB)'),
    ('foreground-latency.png','stopToFull',1,'Last selection to first visible original (ms)'),
]:
    figure, axis = plt.subplots(figsize=(10.7,5.9),layout='constrained')
    for label, color, shift, key in [('Before','#9b572f',-.19,'before'),('After','#136586',.19,'after')]:
        for index, case in enumerate(chart_keys):
            datum = joined[case].get(key)
            if datum is None:
                continue
            value=datum[metric]/divisor
            index_at = index+shift
            axis.barh(index_at,value,height=.34,color=color,label=label if index==0 else '')
            axis.text(value+(.15 if divisor>1 else 18),index_at,f'{value:.2f}' if divisor>1 else f'{value:.0f}',va='center',fontsize=8)
    axis.set(yticks=list(range(len(names))),yticklabels=names,xlabel=axis_label)
    axis.invert_yaxis()
    axis.margins(x=.095)
    axis.grid(axis='x',alpha=.2)
    axis.legend(loc='lower right')
    figure.savefig(root/output,dpi=150)
    plt.close(figure)
