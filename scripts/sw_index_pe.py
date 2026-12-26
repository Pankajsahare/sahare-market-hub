"""Daily index P/E and a rolling series of completed month ends."""
import csv, datetime as dt, json, time, urllib.request
from pathlib import Path
from statistics import median

today = dt.datetime.now(dt.timezone(dt.timedelta(hours=5, minutes=30))).date()
out = Path('index-pe.json')
old = json.loads(out.read_text()) if out.exists() else {}
history = old.get('months', {})
def report(day: dt.date) -> dict:
    time.sleep(1.25)
    url = f'https://archives.nseindia.com/content/indices/ind_close_all_{day:%d%m%Y}.csv'
    try:
        with urllib.request.urlopen(url, timeout=6) as res:
            lines = res.read().decode('utf-8-sig',errors='replace').splitlines()
        if lines: print(day,lines[0][:165],lines[1][:60] if len(lines)>1 else '')
        result = {}
        for raw in csv.DictReader(lines):
            r = {str(k).strip(): str(v).strip() for k,v in raw.items()}
            if r.get('Index Date') not in (day.strftime('%d-%m-%Y'), day.strftime('%d-%b-%Y'),day.strftime('%d-%B-%Y')): continue
            try: pe = float(r['P/E'])
            except (ValueError,KeyError): continue
            name = ' '.join(r['Index Name'].upper().split())
            if name.startswith('NIFTY ') and 0 < pe < 10000: result[name]=pe
        if 'NIFTY 50' in result: return dict(date=day.isoformat(), values=result)
    except (OSError, ValueError, csv.Error) as e:
        print(day, str(e)[:90])
    return {}

def recent(end: dt.date) -> dict:
    for i in range(8):
        day=end-dt.timedelta(days=i)
        if day.weekday()<5:
            found=report(day)
            if found: return found
    return {}

current=recent(today)
if not current or current['date'] < old.get('date',''): raise SystemExit('No fresh NSE data')
end=today.replace(day=1)-dt.timedelta(days=1)
months={}
for _ in range(60):
    key=str(end)[:7]
    m=history.get(key) or recent(end)
    if m and m['date'].startswith(key): months[key]=m
    end=end.replace(day=1)-dt.timedelta(days=1)
def bse(day: str) -> dict:
    time.sleep(1.25)
    date=dt.date.fromisoformat(day)
    url=f'https://www.bseindia.com/downloads/allindices/allindices_{date:%d%m%Y}.csv'
    try:
        with urllib.request.urlopen(url,timeout=9) as res:
            lines=res.read().decode('utf-8-sig',errors='replace').splitlines()
        if lines: print('BSE',lines[0][:240],lines[1][:155] if len(lines)>1 else '',flush=True)
        values={}
        for row in csv.DictReader(lines):
            r={''.join(c for c in k.upper() if c.isalnum()):str(v).strip() for k,v in row.items() if k}
            name=' '.join(r.get('INDEXNAME',r.get('INDEX','')).upper().replace('S&P ','').split())
            if name not in ('BSE SENSEX','BSE 100','BSE 500'): continue
            try: pe=float(r.get('PE',r.get('PERATIO','')))
            except ValueError: continue
            if 0<pe<10000: values[name]=pe
        return values
    except (OSError,ValueError,csv.Error) as e:
        print('BSE',day,str(e)[:100],flush=True)
        return {}

extra=bse(current['date'])
if extra:
    current['values'].update(extra)
    for m in months.values():
        if not any(k.startswith('BSE ') for k in m['values']):
            m['values'].update(bse(m['date']))
rows={}
for name,pe in current['values'].items():
    points=[[m['date'],m['values'][name]] for _,m in sorted(months.items()) if name in m['values']]
    row=dict(pe=pe,points=points)
    if len(points)==60:
        vals=[v for _,v in points]
        p=100*(sum(v<pe for v in vals)+vals.count(pe)/2)/60
        row.update(median=round(median(vals),2),percentile=round(p,2),status=['Very Attractive','Attractive','Fair','Expensive','Very Expensive'][min(4,int(p/20))])
    rows[name]=row
out.write_text(json.dumps(dict(date=current['date'],months=months,rows=rows),sort_keys=True))
print(current['date'],len(months),len(rows))
