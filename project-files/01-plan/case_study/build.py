"""MedLink Behance case study: builds each section as HTML and exports 1400px-wide PNGs with Chrome.

    python make_phones.py      # once (phone mockups from the screens)
    python build.py            # -> out/01_cover.png ... out/12_closing.png
    python build.py 04 07      # only some sections
"""
import os
import pathlib
import subprocess
import sys

HERE = pathlib.Path(__file__).resolve().parent
SEC = HERE / "sections"
OUT = HERE / "out"
CHROME = [r"C:\Program Files\Google\Chrome\Application\chrome.exe",
          r"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe"]
W = 1400


def font(w):
    return (HERE / "assets" / "fonts" / f"Tajawal-{w}.ttf").as_uri()


CSS = f"""
@font-face {{ font-family: Taj; font-weight: 300; src: url("{font('Light')}"); }}
@font-face {{ font-family: Taj; font-weight: 200; src: url("{font('ExtraLight')}"); }}
@font-face {{ font-family: Taj; font-weight: 700; src: url("{font('Bold')}"); }}
@font-face {{ font-family: Taj; font-weight: 800; src: url("{font('ExtraBold')}"); }}
@font-face {{ font-family: Taj; font-weight: 900; src: url("{font('Black')}"); }}
:root {{
  --navy:#0F2E4A; --blue:#184771; --teal-d:#1E6261; --teal:#399391; --teal-l:#46BAAF; --mist:#E5F5F4;
  --ink:#0F2E4A; --body:#3E5A6E; --soft:#7D96A6; --line:#D5E8E7; --paper:#F6FBFB; --white:#fff;
  --red:#C8553D; --amber:#E0A43B;
}}
* {{ box-sizing:border-box; margin:0; padding:0; }}
html,body {{ width:{W}px; background:var(--paper); }}
body {{ font-family:Taj, sans-serif; color:var(--ink); -webkit-font-smoothing:antialiased; }}
.sec {{ position:relative; width:{W}px; overflow:hidden; padding:110px 110px; }}
.label {{ font-weight:700; font-size:18px; letter-spacing:.22em; text-transform:uppercase; color:var(--teal); display:flex; align-items:center; gap:14px; }}
.label::before {{ content:""; width:38px; height:3px; border-radius:3px; background:var(--teal-l); }}
h1 {{ font-weight:900; font-size:96px; line-height:1.0; letter-spacing:-.02em; }}
h2 {{ font-weight:800; font-size:62px; line-height:1.08; letter-spacing:-.015em; margin-top:22px; }}
h3 {{ font-weight:800; font-size:30px; line-height:1.2; }}
p, li {{ font-weight:300; font-size:24px; line-height:1.55; color:var(--body); }}
b, strong {{ font-weight:700; color:var(--ink); }}
.lead {{ font-size:30px; line-height:1.5; max-width:980px; margin-top:26px; }}
.card {{ background:#fff; border-radius:30px; box-shadow:0 18px 50px rgba(15,46,74,.08); padding:44px; }}
.chip {{ display:inline-flex; align-items:center; gap:10px; padding:12px 22px; border-radius:999px; font-weight:700; font-size:19px; }}
.phone {{ position:absolute; filter: drop-shadow(0 30px 40px rgba(15,46,74,.22)); }}
.dot {{ width:12px; height:12px; border-radius:50%; display:inline-block; }}
.num {{ font-weight:900; color:var(--teal-l); }}
ul.clean {{ list-style:none; }}
ul.clean li {{ position:relative; padding-left:34px; margin:10px 0; }}
ul.clean li::before {{ content:""; position:absolute; left:2px; top:15px; width:14px; height:14px; border-radius:50%; background:var(--teal-l); box-shadow:0 0 0 5px rgba(70,186,175,.18); }}
.dark {{ background:radial-gradient(1200px 700px at 85% 10%, #1E6261 0%, transparent 60%), linear-gradient(160deg,#0F2E4A 0%,#123A5C 55%,#0F2E4A 100%); color:#fff; }}
.dark p, .dark li {{ color:#C9DCE3; }}
.dark b {{ color:#fff; }}
.dark .label {{ color:var(--teal-l); }}
.blob {{ position:absolute; border-radius:50%; filter:blur(10px); opacity:.55; }}
.bignum {{ position:absolute; font-weight:900; font-size:420px; line-height:1; color:rgba(57,147,145,.07); letter-spacing:-.04em; }}
.photo {{ border-radius:30px; overflow:hidden; position:relative; }}
.photo img {{ width:100%; height:100%; object-fit:cover; display:block; }}
.cap {{ position:absolute; left:0; right:0; bottom:0; padding:34px 36px; color:#fff; background:linear-gradient(transparent, rgba(10,30,48,.88)); }}
.cap h3 {{ color:#fff; }}
.cap p {{ color:#D7E6EA; font-size:20px; }}
"""

P = lambda name: f"../assets/phones/{name}.png"
PH = lambda name: f"../assets/photos/{name}.png"
LOGO = "../assets/logo.png"

ICON = {
    "user": '<circle cx="24" cy="17" r="8"/><path d="M8 41c1-9 8-14 16-14s15 5 16 14"/>',
    "desk": '<circle cx="24" cy="14" r="7"/><path d="M10 34c1-7 7-11 14-11s13 4 14 11"/><rect x="6" y="34" width="36" height="8" rx="2"/>',
    "doc": '<circle cx="24" cy="15" r="7.5"/><path d="M9 41c1-9 7-14 15-14s14 5 15 14"/><path d="M19 29v6a5 5 0 0 0 10 0v-6"/><circle cx="29" cy="37" r="2.5"/>',
    "clock": '<circle cx="24" cy="24" r="17"/><path d="M24 14v11l7 5"/>',
    "phone": '<rect x="14" y="5" width="20" height="38" rx="5"/><path d="M21 37h6"/>',
    "paper": '<path d="M13 6h15l8 8v28H13z"/><path d="M28 6v8h8M18 22h13M18 29h13M18 36h8"/>',
    "crowd": '<circle cx="15" cy="17" r="5"/><circle cx="33" cy="17" r="5"/><circle cx="24" cy="13" r="6"/><path d="M5 38c1-7 5-10 10-10M43 38c-1-7-5-10-10-10M13 40c1-8 5-12 11-12s10 4 11 12"/>',
    "search": '<circle cx="21" cy="21" r="12"/><path d="M30 30l11 11"/>',
    "info": '<rect x="9" y="7" width="30" height="34" rx="5"/><path d="M16 17h16M16 24h16M16 31h10"/>',
    "cal": '<rect x="7" y="10" width="34" height="31" rx="5"/><path d="M7 19h34M16 6v8M32 6v8"/><path d="M17 29l5 5 9-9"/>',
    "bell": '<path d="M12 33V22a12 12 0 0 1 24 0v11l3 4H9z"/><path d="M20 41a4 4 0 0 0 8 0"/>',
    "queue": '<rect x="8" y="8" width="32" height="32" rx="8"/><path d="M18 30V18l-3 3M27 18h6l-6 12h6"/>',
    "pin": '<path d="M24 43s14-13 14-23a14 14 0 0 0-28 0c0 10 14 23 14 23z"/><circle cx="24" cy="20" r="5"/>',
    "check": '<circle cx="24" cy="24" r="17"/><path d="M16 24l6 6 11-12"/>',
    "spark": '<path d="M24 5v10M24 33v10M5 24h10M33 24h10M11 11l7 7M30 30l7 7M37 11l-7 7M18 30l-7 7"/>',
    "arrow": '<path d="M8 24h30M28 14l10 10-10 10"/>',
}


def icon(name, size=40, color="currentColor", sw=3):
    return (f'<svg width="{size}" height="{size}" viewBox="0 0 48 48" fill="none" stroke="{color}" '
            f'stroke-width="{sw}" stroke-linecap="round" stroke-linejoin="round">{ICON[name]}</svg>')


def ibadge(name, bg="var(--mist)", fg="var(--teal-d)", size=78, isz=40):
    return (f'<div style="width:{size}px;height:{size}px;border-radius:{size*0.32}px;background:{bg};color:{fg};'
            f'display:flex;align-items:center;justify-content:center;flex:none">{icon(name, isz)}</div>')


def foot(n, title):
    return (f'<div style="position:absolute;left:110px;right:110px;bottom:46px;display:flex;justify-content:space-between;'
            f'font-weight:700;font-size:16px;letter-spacing:.18em;color:var(--soft);text-transform:uppercase">'
            f'<span>MedLink · Case Study</span><span>{n} — {title}</span></div>')


SECTIONS = {}


def section(key, height, cls=""):
    def deco(fn):
        SECTIONS[key] = (height, cls, fn)
        return fn
    return deco


# ----------------------------------------------------------------------------- 01 cover
@section("01_cover", 1180)
def cover():
    return f"""
<div class="blob" style="width:900px;height:900px;right:-260px;top:-180px;background:radial-gradient(circle,#BFE9E4,transparent 65%)"></div>
<div class="blob" style="width:700px;height:700px;left:-300px;bottom:-320px;background:radial-gradient(circle,#D6EAF5,transparent 65%)"></div>
<div style="position:absolute;right:-120px;top:140px;width:820px;height:820px;border-radius:50%;border:2px dashed rgba(57,147,145,.25)"></div>
<div style="position:absolute;right:20px;top:280px;width:540px;height:540px;border-radius:50%;background:linear-gradient(150deg,#1E6261,#0F2E4A)"></div>
<img class="phone" src="{P('p4')}" style="width:310px;right:330px;top:220px;transform:rotate(-8deg)">
<img class="phone" src="{P('s_home_current')}" style="width:310px;right:70px;top:330px;transform:rotate(7deg)">
<div style="position:relative;z-index:2;width:560px">
  <img src="{LOGO}" style="width:300px;display:block;margin:20px 0 70px -10px">
  <div class="label">UI/UX Case Study · 2026</div>
  <h1 style="margin-top:28px">Clinic queue,<br><span style="color:var(--teal)">made clear.</span></h1>
  <p class="lead" style="font-size:29px;max-width:520px">From unpredictable waiting to a clear appointment and a clear turn.</p>
  <div style="display:flex;gap:14px;margin-top:46px;flex-wrap:wrap">
    <span class="chip" style="background:var(--navy);color:#fff">{icon('phone',22,'#fff',3.2)} Patient App</span>
    <span class="chip" style="background:#fff;color:var(--navy);box-shadow:0 8px 24px rgba(15,46,74,.08)">{icon('desk',22,'#1E6261',3.2)} Secretary App</span>
    <span class="chip" style="background:var(--mist);color:var(--teal-d)">{icon('queue',22,'#1E6261',3.2)} Live Queue</span>
  </div>
</div>
<div style="position:absolute;left:110px;bottom:70px;display:flex;gap:70px">
  <div><div style="font-weight:700;font-size:15px;letter-spacing:.2em;color:var(--soft)">PLATFORM</div><div style="font-weight:700;font-size:22px;margin-top:6px">iOS · Android · Web</div></div>
  <div><div style="font-weight:700;font-size:15px;letter-spacing:.2em;color:var(--soft)">LANGUAGE</div><div style="font-weight:700;font-size:22px;margin-top:6px">Arabic · RTL</div></div>
  <div><div style="font-weight:700;font-size:15px;letter-spacing:.2em;color:var(--soft)">LOCATION</div><div style="font-weight:700;font-size:22px;margin-top:6px">Syria</div></div>
</div>"""


# ----------------------------------------------------------------------------- 02 story + problem
@section("02_problem", 1800)
def problem():
    pain = lambda ic, t, d: f'<div style="display:flex;gap:22px;align-items:flex-start;margin-top:26px">{ibadge(ic, size=64, isz=34)}<div><h3 style="font-size:25px">{t}</h3><p style="font-size:21px;margin-top:4px">{d}</p></div></div>'
    return f"""
<div class="bignum" style="right:-30px;top:-60px">01</div>
<div class="label">How it started</div>
<h2 style="max-width:1000px">It started with a problem<br>we all live with.</h2>
<p class="lead">Long waiting in doctors' clinics. When we visited clinics and talked to doctors and secretaries, we found the problem is <b>not only on the patient's side</b> — the staff who organize appointments suffer too. That is where MedLink started.</p>

<div style="display:flex;gap:40px;margin-top:80px;align-items:stretch">
  <div class="photo" style="width:560px;height:760px;flex:none">
    <img src="{PH('waiting_room')}" style="object-position:28% 50%">
    <div class="cap"><div style="font-weight:900;font-size:76px;line-height:1;color:var(--teal-l)">6h+</div><p style="margin-top:8px">Waiting time patients told us about — with no idea when they would go in.</p></div>
  </div>
  <div style="flex:1;display:flex;flex-direction:column;gap:32px">
    <div class="card" style="flex:1">
      <div class="label" style="color:var(--red)">For patients</div>
      {pain('clock','Hours of waiting','Waiting can last 6 hours or more inside the clinic.')}
      {pain('queue','No exact time','Nobody knows when they will go in, so the whole day is lost.')}
      {pain('crowd','Arguments over turns','Hardest for the elderly, children and employees.')}
    </div>
    <div class="card" style="flex:1">
      <div class="label" style="color:var(--amber)">For clinic staff</div>
      {pain('phone','Endless calls','"When is my turn?" — again and again.')}
      {pain('crowd','A crowded clinic','The waiting room fills up early in the day.')}
      {pain('paper','Paper scheduling','The whole day is managed in a notebook.')}
    </div>
  </div>
</div>

<div style="margin-top:44px;border-radius:30px;padding:46px 54px;background:var(--navy);color:#fff;display:flex;gap:40px;align-items:center">
  <div style="font-weight:700;font-size:18px;letter-spacing:.2em;color:var(--teal-l);flex:none;width:220px">PROBLEM<br>STATEMENT</div>
  <p style="color:#E3EEF2;font-size:27px;line-height:1.45">Patients don't know when they will actually go in, so they wait for hours. Clinics manage the day's queue on paper, so staff are under constant pressure.</p>
</div>
{foot('02','The Problem')}"""


# ----------------------------------------------------------------------------- 03 mission + research
@section("03_research", 2010)
def research():
    col = lambda ic, who, items, c: f'''<div class="card" style="flex:1;padding:40px">
      <div style="display:flex;align-items:center;gap:18px">{ibadge(ic, bg=c, fg="#fff", size=70, isz=38)}<h3>{who}</h3></div>
      <ul class="clean" style="margin-top:22px">{''.join(f"<li style='font-size:22px'>{i}</li>" for i in items)}</ul></div>'''
    return f"""
<div style="display:flex;gap:30px;height:520px">
  <div class="photo" style="flex:1"><img src="{PH('waiting_room')}" style="object-position:30% 45%">
    <div class="cap"><div class="label" style="color:var(--teal-l)">The Problem</div><h3 style="font-size:34px;margin-top:10px">A waiting room with no clock</h3></div></div>
  <div class="photo" style="flex:1"><img src="{PH('reception')}" style="object-position:50% 50%">
    <div class="cap"><div class="label" style="color:var(--teal-l)">The Mission</div><h3 style="font-size:34px;margin-top:10px">A clear appointment, a clear turn</h3></div></div>
</div>
<p class="lead" style="max-width:1180px;margin-top:50px">Help the patient <b>book</b>, know their <b>place in the queue</b> and their <b>expected time</b> to go in — and help the clinic manage the waiting list <b>without paper</b>.</p>

<div style="margin-top:100px" class="label">Research</div>
<h2>How we knew the problem was real</h2>
<div style="display:flex;gap:30px;margin-top:50px;align-items:stretch">
  <div style="width:380px;flex:none;border-radius:30px;background:linear-gradient(160deg,#1E6261,#0F2E4A);color:#fff;padding:44px;position:relative;overflow:hidden">
    <div style="font-weight:900;font-size:170px;line-height:.9;color:var(--teal-l)">7</div>
    <div style="font-weight:800;font-size:32px;margin-top:10px">clinics visited</div>
    <p style="color:#CFE2E6;font-size:21px;margin-top:10px">in Rural Damascus</p>
    {icon('pin',140,'rgba(255,255,255,.08)',2)}
  </div>
  <div style="flex:1;display:flex;flex-direction:column;gap:24px">
    <div class="card" style="display:flex;gap:26px;align-items:center;padding:36px 40px"><div class="num" style="font-size:54px">01</div><div><h3 style="font-size:26px">Study the real problems</h3><p style="font-size:21px">Visits to 7 clinics to see what really happens in the waiting room.</p></div></div>
    <div class="card" style="display:flex;gap:26px;align-items:center;padding:36px 40px"><div class="num" style="font-size:54px">02</div><div><h3 style="font-size:26px">Go where the pressure is</h3><p style="font-size:21px">We focused on clinics known for heavy patient pressure to understand waiting more deeply.</p></div></div>
    <div style="border-radius:30px;background:var(--mist);padding:34px 40px"><p style="font-size:23px"><b>What we found:</b> long waiting and not knowing when you will go in were the most repeated problems.</p></div>
  </div>
</div>
<div style="display:flex;gap:28px;margin-top:30px">
  {col('user','Patients',['Long waiting','Unclear entry time','Hard to plan their day'],'#399391')}
  {col('desk','Secretaries',['Pressure all day','Many questions about entry time'],'#184771')}
  {col('doc','Doctors',['Need better organization of patient flow inside the clinic'],'#1E6261')}
</div>
{foot('03','Mission & Research')}"""


# ----------------------------------------------------------------------------- 04 users + process
@section("04_users_process", 1930)
def users_process():
    user = lambda ic, c, who, tag, d: f'''<div style="flex:1;text-align:center">
      <div style="width:190px;height:190px;border-radius:50%;margin:0 auto;background:{c};display:flex;align-items:center;justify-content:center;color:#fff;box-shadow:0 22px 40px rgba(15,46,74,.18)">{icon(ic,96,'#fff',2.6)}</div>
      <div class="chip" style="background:var(--mist);color:var(--teal-d);margin-top:26px;font-size:15px;letter-spacing:.14em">{tag}</div>
      <h3 style="margin-top:14px;font-size:32px">{who}</h3><p style="font-size:21px;margin:10px auto 0;max-width:300px">{d}</p></div>'''
    stops = [("First idea", "A different picture of the solution", 120, 300),
             ("Field visits", "Understanding how clinics really work", 345, 140),
             ("Real needs", "Feedback from patients, doctors & secretaries", 590, 300),
             ("Flexible solution", "Building the system around reality", 835, 140),
             ("Pilot stage", "Two doctors agreed to try MedLink", 1060, 300)]
    pts = "".join(f'<div style="position:absolute;left:{x-60}px;top:{y-60}px;width:120px;height:120px;border-radius:50%;background:{["#399391","#46BAAF","#184771","#1E6261","#0F2E4A"][i]};color:#fff;display:flex;align-items:center;justify-content:center;font-weight:900;font-size:44px;box-shadow:0 0 0 12px #fff,0 20px 40px rgba(15,46,74,.2)">{i+1}</div>'
                  f'<div style="position:absolute;left:{x-125}px;top:{y+(80 if y>200 else -150)}px;width:250px;text-align:center"><h3 style="font-size:25px">{t}</h3><p style="font-size:19px;line-height:1.4;margin-top:4px">{d}</p></div>'
                  for i, (t, d, x, y) in enumerate(stops))
    return f"""
<div class="label">Who are our users?</div>
<h2>Three people, one queue</h2>
<div style="display:flex;gap:30px;margin-top:70px">
  {user('user','#399391','Patient','USER','Searches for a doctor, books, and follows their turn and expected time.')}
  {user('desk','#184771','Secretary','USER','Manages the patients&#8217; order, queue updates and notifications.')}
  {user('doc','#1E6261','Doctor','CUSTOMER','Decides to adopt the system in the clinic.')}
</div>
<p style="text-align:center;margin-top:44px;font-size:20px;color:var(--soft)">Health authorities — a possible future role in helping MedLink grow (not a current partnership).</p>

<div style="margin-top:110px" class="label">Design process</div>
<h2>How the solution grew from research</h2>
<div style="position:relative;height:560px;margin-top:40px">
  <svg width="1180" height="560" style="position:absolute;left:0;top:0" fill="none">
    <path d="M120 300 C 220 300, 245 140, 345 140 S 490 300, 590 300 S 735 140, 835 140 S 960 300, 1060 300" stroke="#46BAAF" stroke-width="4" stroke-dasharray="4 14" stroke-linecap="round"/>
  </svg>
  {pts}
</div>
<div style="display:flex;gap:28px">
  <div class="card" style="flex:1.3;display:flex;gap:26px;align-items:flex-start">{ibadge('spark', size=72, isz=38)}<div><div class="label" style="font-size:15px">One need that changed the solution</div><p style="margin-top:12px;font-size:23px">A doctor suggested <b>booking through the app with an optional payment</b>, to help confirm the appointment.</p></div></div>
  <div style="flex:1;border-radius:30px;background:var(--navy);padding:44px"><div class="label" style="font-size:15px;color:var(--teal-l)">Result</div><p style="margin-top:12px;font-size:23px;color:#DCE9EE">We didn't build a ready-made system and then look for a problem. We designed a <b style="color:#fff">flexible system that fits the clinic's reality.</b></p></div>
</div>
{foot('04','Users & Process')}"""


# ----------------------------------------------------------------------------- 05 planning + journey
@section("05_journey", 1560)
def journey():
    stat = lambda n, t: f'<div style="flex:1;border-radius:26px;background:#fff;padding:34px 30px;box-shadow:0 14px 40px rgba(15,46,74,.07)"><div style="font-weight:900;font-size:64px;line-height:1;color:var(--teal)">{n}</div><p style="font-size:20px;margin-top:10px;line-height:1.35">{t}</p></div>'
    steps = [("search", "Search", "Finds the doctor", "p5"), ("info", "Learn", "Specialty, fee, hours, notes", "p6"),
             ("cal", "Book", "Nearest slot or a day", "p7"), ("check", "Confirm", "Booking number & time", "p8"),
             ("queue", "Track", "Number in the queue", "p3"), ("pin", "Arrive", "Expected time to go in", "p4")]
    cols = "".join(f'''<div style="flex:1;text-align:center;position:relative">
        <div style="width:66px;height:66px;margin:0 auto;border-radius:50%;background:{'var(--navy)' if i%2 else 'var(--teal)'};color:#fff;display:flex;align-items:center;justify-content:center">{icon(ic,32,'#fff',3)}</div>
        <div style="font-weight:700;font-size:15px;letter-spacing:.2em;color:var(--teal);margin-top:16px">STEP {i+1}</div>
        <h3 style="font-size:28px;margin-top:4px">{t}</h3><p style="font-size:18px;line-height:1.35;margin-top:4px;min-height:50px">{d}</p>
        <img src="{P(ph)}" style="width:170px;margin-top:22px;filter:drop-shadow(0 18px 24px rgba(15,46,74,.2))"></div>''' for i, (ic, t, d, ph) in enumerate(steps))
    return f"""
<div class="label">Planning</div>
<h2>From idea to a clear scope</h2>
<div style="display:flex;gap:22px;margin-top:50px">
  {stat('3','Phases: MVP · V1 · V2 with a colour code')}
  {stat('19','Patient user stories + full secretary stories')}
  {stat('13','Screens planned: 7 patient + 6 secretary')}
  {stat('60+','Functional requirements in the SRS v1.0')}
</div>
<div style="margin-top:34px;border-radius:30px;background:var(--mist);padding:34px 44px;display:flex;align-items:center;gap:22px;flex-wrap:wrap">
  <span style="font-weight:700;font-size:17px;letter-spacing:.2em;color:var(--teal-d);margin-right:12px">THE CORE PATH</span>
  {''.join(f'<span class="chip" style="background:#fff;color:var(--navy);font-size:22px">{t}</span>' + (icon('arrow',30,'#399391',3) if i<3 else '') for i,t in enumerate(['Book','Notify','Track the queue','Manage the queue']))}
</div>
<div style="margin-top:100px" class="label">Patient journey</div>
<h2>From start to finish</h2>
<div style="position:relative;margin-top:60px">
  <div style="position:absolute;left:90px;right:90px;top:32px;height:3px;background:repeating-linear-gradient(90deg,#46BAAF 0 10px,transparent 10px 22px)"></div>
  <div style="display:flex;gap:10px;position:relative">{cols}</div>
</div>
{foot('05','Planning & Journey')}"""


# ----------------------------------------------------------------------------- 06 patient app
@section("06_patient_app", 1500, "dark")
def patient_app():
    feat = lambda ic, t, d: f'<div style="display:flex;gap:20px;align-items:flex-start;margin-bottom:26px">{ibadge(ic,bg="rgba(70,186,175,.16)",fg="#46BAAF",size=58,isz=30)}<div><h3 style="font-size:24px;color:#fff">{t}</h3><p style="font-size:19px;line-height:1.45;margin-top:3px">{d}</p></div></div>'
    return f"""
<div class="label">The solution · 01</div>
<h2 style="color:#fff">Patient App</h2>
<p class="lead" style="max-width:640px;font-size:26px">Book from home, follow your turn live, and arrive close to your time.</p>
<div style="display:flex;margin-top:60px">
  <div style="width:500px;flex:none">
    {feat('phone','Simple login','Full name and phone number only — easy for elderly users.')}
    {feat('check','OTP verification','A code by SMS makes sure the phone number is real.')}
    {feat('search','Find a doctor','Search by name; cards show specialty, fee, contact, hours and notes.')}
    {feat('cal','Book in one screen','Nearest available slot or choose a day — the system sets the time.')}
    {feat('queue','Live queue tracking','Your number, the number being examined, and your expected time.')}
    {feat('bell','Notifications','Reminders, delays, postponements and cancellations — no calls needed.')}
  </div>
</div>
<div style="position:absolute;right:-60px;top:360px;width:760px;height:760px;border-radius:50%;background:radial-gradient(circle,rgba(70,186,175,.35),transparent 62%)"></div>
<img class="phone" src="{P('p1')}" style="width:270px;right:420px;top:440px;transform:rotate(-6deg)">
<img class="phone" src="{P('p4')}" style="width:300px;right:190px;top:320px;z-index:2">
<img class="phone" src="{P('p9')}" style="width:270px;right:-40px;top:470px;transform:rotate(6deg)">
{foot('06','Patient App').replace('var(--soft)','#6F8FA3')}"""


# ----------------------------------------------------------------------------- 07 secretary app
@section("07_secretary_app", 1560)
def secretary_app():
    feat = lambda t, d: f'<div class="card" style="padding:28px 30px"><h3 style="font-size:23px">{t}</h3><p style="font-size:18px;line-height:1.45;margin-top:6px">{d}</p></div>'
    return f"""
<div class="label">The solution · 02</div>
<h2>Secretary App</h2>
<p class="lead" style="max-width:900px;font-size:26px">One daily dashboard that runs the clinic's queue — no notebook, fewer calls.</p>
<div style="position:relative;height:760px;margin-top:40px">
  <div style="position:absolute;left:50%;top:60px;transform:translateX(-50%);width:1000px;height:640px;border-radius:50%;background:radial-gradient(ellipse,#D3EEEB,transparent 65%)"></div>
  <img class="phone" src="{P('s_settings1')}" style="width:250px;left:0;top:150px;transform:rotate(-7deg)">
  <img class="phone" src="{P('s_add')}" style="width:270px;left:220px;top:70px;transform:rotate(-3deg)">
  <img class="phone" src="{P('s_home_current')}" style="width:300px;left:450px;top:20px;z-index:3">
  <img class="phone" src="{P('s_table')}" style="width:270px;left:710px;top:70px;transform:rotate(3deg);z-index:2">
  <img class="phone" src="{P('s_postpone_time')}" style="width:250px;left:930px;top:150px;transform:rotate(7deg)">
</div>
<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:22px;margin-top:10px">
  {feat('Clinic setup','Examination fee and notes for patients.')}
  {feat('Appointment settings','Daily capacity, booking window, standard length.')}
  {feat('Weekly schedule','Turn each day on or off and set its hours once.')}
  {feat("Today's dashboard","Bookings count and the patient being examined now.")}
  {feat("Today's queue",'Quick actions: Cancel · Postpone · Examine now.')}
  {feat('Postpone','One or many appointments, to another hour or day.')}
  {feat('Add a patient','Phone bookings and walk-ins in the same system.')}
  {feat('Appointment table','Browse days, search by name or phone, see statuses.')}
</div>
{foot('07','Secretary App')}"""


# ----------------------------------------------------------------------------- 08 highlights
HL = [("p4", "Live queue tracking", "Know your number and your expected time. Wait wherever you like and arrive close to your turn.", "Patient"),
      ("p7", "Book in under a minute", "Choose a doctor, choose the nearest appointment or a day, and confirm with one tap.", "Patient"),
      ("s_home_list", "Today's queue, one screen", "The current patient, the next patients and quick actions: Cancel, Postpone, Examine now.", "Secretary"),
      ("s_postpone_day", "Postpone without losing patients", "Doctor running late or an emergency? Move one appointment or the whole day to another hour or day.", "Secretary"),
      ("s_add", "Add a patient by phone", "Phone bookings and walk-ins live in the same system as app bookings.", "Secretary"),
      ("p9", "Instant notifications", "Patients hear about reminders, delays and changes before anyone has to call.", "Patient")]


def hl_rows(items, start_index):
    out = []
    for j, (ph, t, d, who) in enumerate(items):
        i = start_index + j
        pat = who == "Patient"
        txt = f'''<div style="width:540px"><div class="num" style="font-size:22px;letter-spacing:.1em">0{i+1}</div>
            <div class="chip" style="background:{'var(--mist)' if pat else '#E3EAF3'};color:{'var(--teal-d)' if pat else 'var(--blue)'};font-size:15px;letter-spacing:.16em;margin-top:14px">{who.upper()} APP</div>
            <h3 style="font-size:46px;margin-top:20px;line-height:1.1">{t}</h3><p style="font-size:24px;margin-top:16px">{d}</p></div>'''
        img = f'''<div style="width:560px;height:540px;border-radius:44px;position:relative;overflow:hidden;background:{'linear-gradient(150deg,#46BAAF,#1E6261)' if pat else 'linear-gradient(150deg,#184771,#0F2E4A)'}">
            <div style="position:absolute;width:420px;height:420px;border-radius:50%;left:70px;top:60px;background:rgba(255,255,255,.08)"></div>
            <img src="{P(ph)}" style="position:absolute;width:220px;left:170px;top:40px;filter:drop-shadow(0 24px 30px rgba(10,30,48,.35))"></div>'''
        a, b = (img, txt) if i % 2 == 0 else (txt, img)
        out.append(f'<div style="display:flex;justify-content:space-between;align-items:center;margin-top:{60 if j else 0}px">{a}{b}</div>')
    return "".join(out)


@section("08_highlights", 2260)
def highlights():
    return f"""
<div class="label">Feature highlights</div>
<h2>Small screens, big relief</h2>
<div style="margin-top:60px">{hl_rows(HL[:3], 0)}</div>
{foot('08','Highlights')}"""


@section("08b_highlights", 1930)
def highlights_b():
    return f"""<div>{hl_rows(HL[3:], 3)}</div>
{foot('08','Highlights')}"""


# ----------------------------------------------------------------------------- 09 screens gallery
@section("09_screens", 2050, "dark")
def screens():
    pat = ["p1", "p2", "p5", "p6", "p7", "p8", "p3", "p4", "p9"]
    sec = ["s_login", "s_settings1", "s_settings2", "s_home_empty", "s_home_list", "s_home_current", "s_add", "s_table", "s_postpone_day", "s_postpone_time"]
    row = lambda items, w: ''.join(f'<img src="{P(k)}" style="width:{w}px;filter:drop-shadow(0 16px 22px rgba(0,0,0,.35))">' for k in items)
    return f"""
<div class="label">All screens</div>
<h2 style="color:#fff">19 screens, two apps</h2>
<div style="display:flex;align-items:center;gap:16px;margin-top:60px"><span class="chip" style="background:rgba(70,186,175,.16);color:#46BAAF">{icon('user',22,'#46BAAF',3)} Patient App · 9</span></div>
<div style="display:flex;flex-wrap:wrap;gap:26px 20px;margin-top:34px">{row(pat[:5],218)}</div>
<div style="display:flex;flex-wrap:wrap;gap:26px 20px;margin-top:26px">{row(pat[5:],218)}</div>
<div style="display:flex;align-items:center;gap:16px;margin-top:70px"><span class="chip" style="background:rgba(255,255,255,.1);color:#fff">{icon('desk',22,'#fff',3)} Secretary App · 10</span></div>
<div style="display:flex;flex-wrap:wrap;gap:26px 20px;margin-top:34px">{row(sec[:5],218)}</div>
{foot('09','Screens').replace('var(--soft)','#6F8FA3')}"""


@section("09b_screens", 760, "dark")
def screens_b():
    sec = ["s_home_current", "s_add", "s_table", "s_postpone_day", "s_postpone_time"]
    row = ''.join(f'<img src="{P(k)}" style="width:218px;filter:drop-shadow(0 16px 22px rgba(0,0,0,.35))">' for k in sec)
    return f"""<div style="display:flex;flex-wrap:wrap;gap:26px 20px;margin-top:-30px">{row}</div>
{foot('09','Screens').replace('var(--soft)','#6F8FA3')}"""


# ----------------------------------------------------------------------------- 10 style guide
@section("10_style_guide", 1720)
def style_guide():
    sw = lambda hexc, name, role, dark=True: f'''<div style="flex:1"><div style="height:170px;border-radius:26px;background:{hexc};{'' if dark else 'border:1px solid var(--line);'}box-shadow:0 12px 30px rgba(15,46,74,.08)"></div>
        <div style="font-weight:800;font-size:22px;margin-top:16px">{hexc}</div><p style="font-size:17px;line-height:1.35">{name}<br><span style="color:var(--soft)">{role}</span></p></div>'''
    return f"""
<div class="bignum" style="right:-10px;top:30px;font-size:360px">Aa</div>
<div class="label">Style guide</div>
<h2>Built for Arabic, right to left</h2>
<div style="display:flex;gap:60px;margin-top:60px;align-items:flex-end">
  <div style="width:520px">
    <div style="font-weight:700;font-size:16px;letter-spacing:.2em;color:var(--soft)">TYPEFACE</div>
    <div style="font-weight:900;font-size:120px;line-height:1;margin-top:10px">Tajawal</div>
    <p style="font-size:22px;margin-top:14px">One family for Arabic and Latin — friendly, clear and highly readable on small screens.</p>
    <div style="display:flex;gap:26px;margin-top:26px;font-size:24px"><span style="font-weight:300">Light</span><span style="font-weight:700">Bold</span><span style="font-weight:800">ExtraBold</span><span style="font-weight:900">Black</span></div>
  </div>
  <div class="card" style="flex:1;direction:rtl;text-align:right;padding:40px 46px">
    <div style="font-weight:800;font-size:56px;line-height:1.2">مدير العيادة الذكي</div>
    <div style="font-weight:700;font-size:30px;margin-top:10px;color:var(--teal-d)">تابع دورك لحظة بلحظة</div>
    <div style="font-weight:300;font-size:24px;margin-top:10px;color:var(--body)">احجز موعدك واعرف الوقت المتوقع لدخولك دون انتظار طويل.</div>
  </div>
</div>

<div style="margin-top:90px;font-weight:700;font-size:16px;letter-spacing:.2em;color:var(--soft)">COLOURS</div>
<div style="display:flex;gap:22px;margin-top:22px">
  {sw('#0F2E4A','Deep navy','Headers · primary buttons')}
  {sw('#184771','Blue','Accents · highlights')}
  {sw('#1E6261','Dark teal','Secondary buttons')}
  {sw('#399391','Teal','Icons · links')}
  {sw('#46BAAF','Light teal','Live states · charts')}
  {sw('#E5F5F4','Mist','Backgrounds · chips', False)}
</div>

<div style="margin-top:90px;font-weight:700;font-size:16px;letter-spacing:.2em;color:var(--soft)">UI KIT</div>
<div style="display:grid;grid-template-columns:1.1fr 1fr;gap:28px;margin-top:22px;direction:rtl">
  <div class="card" style="display:flex;flex-direction:column;gap:22px">
    <div style="height:72px;border-radius:20px;background:linear-gradient(90deg,#0F3B57,#0F2E4A);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:26px">دخول</div>
    <div style="height:72px;border-radius:999px;background:#3E6F6C;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:24px">تتبع الدور</div>
    <div style="height:72px;border-radius:18px;background:#fff;border:1px solid var(--line);box-shadow:0 6px 16px rgba(15,46,74,.06);display:flex;align-items:center;justify-content:space-between;padding:0 26px;font-size:22px;color:var(--soft)"><span>ابحث باسم الطبيب...</span>{icon('search',28,'#7D96A6',3)}</div>
    <div style="display:flex;gap:14px;align-items:center">
      <span class="chip" style="background:#E3F1F0;color:var(--teal-d);font-size:18px">محجوز</span>
      <span class="chip" style="background:#E3F1F0;color:var(--teal-d);font-size:18px">مؤجل</span>
      <span style="flex:1"></span>
      <span style="width:84px;height:44px;border-radius:999px;background:var(--teal-d);position:relative"><span style="position:absolute;left:6px;top:6px;width:32px;height:32px;border-radius:50%;background:#fff"></span></span>
    </div>
  </div>
  <div class="card" style="display:flex;flex-direction:column;gap:22px">
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px">
      <div style="border-radius:20px;background:#E3F1F0;border:1px solid #CFE5E3;padding:18px;text-align:center;font-weight:700;font-size:21px;line-height:1.4">السبت<br>12 سبتمبر</div>
      <div style="border-radius:20px;background:#E3F1F0;border:1px solid #CFE5E3;padding:18px;text-align:center;font-weight:700;font-size:21px;line-height:1.4">الأحد<br>13 سبتمبر</div>
    </div>
    <div style="display:flex;gap:16px">
      <span class="chip" style="background:var(--navy);color:#fff;font-size:20px;padding:14px 30px">10:00</span>
      <span class="chip" style="background:#E3F1F0;color:var(--navy);font-size:20px;padding:14px 30px">09:30</span>
      <span class="chip" style="background:#E3F1F0;color:var(--navy);font-size:20px;padding:14px 30px">11:30</span>
    </div>
    <div style="border-radius:22px;border:1px solid var(--line);padding:18px 22px;display:flex;align-items:center;gap:18px">
      <div style="width:52px;height:52px;border-radius:50%;background:var(--navy);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:22px">2</div>
      <div style="flex:1"><div style="font-weight:700;font-size:22px">محمود خالد</div><div style="font-size:17px;color:var(--soft)">055 987 6543</div></div>
      <div style="text-align:center"><div style="font-weight:700;font-size:20px">09:30</div><span class="chip" style="background:#E3F1F0;color:var(--teal-d);font-size:14px;padding:4px 14px">محجوز</span></div>
    </div>
  </div>
</div>
{foot('10','Style Guide')}"""


# ----------------------------------------------------------------------------- 11 status + next
@section("11_next", 1840)
def next_steps():
    built = ["Patient app", "Secretary app", "Booking & queue tracking", "Expected time", "Notifications", "Responsive for all screens", "Website · medlink-sy.com"]
    prove = ["Booking and tracking are easy", "The expected time is accurate", "Managing the queue is easy", "It fits the clinic's real workflow"]
    loop = ["Test", "Feedback & data", "Improve", "Re-test", "Grow"]
    return f"""
<div class="label">Where we are now</div>
<h2>From building to real-world testing</h2>
<div style="display:flex;gap:28px;margin-top:56px">
  <div class="card" style="flex:1"><div class="label" style="font-size:15px">Built</div>
    <div style="margin-top:18px">{''.join(f'<div style="display:flex;align-items:center;gap:14px;margin:13px 0">{icon("check",30,"#399391",3)}<span style="font-weight:700;font-size:23px">{b}</span></div>' for b in built)}</div></div>
  <div style="flex:1;display:flex;flex-direction:column;gap:28px">
    <div style="border-radius:30px;background:linear-gradient(150deg,#1E6261,#0F2E4A);padding:44px;color:#fff">
      <div class="label" style="font-size:15px;color:var(--teal-l)">Now</div>
      <div style="display:flex;align-items:baseline;gap:18px;margin-top:14px"><span style="font-weight:900;font-size:110px;line-height:.9;color:var(--teal-l)">2</span><span style="font-weight:800;font-size:30px">doctors agreed<br>to start the pilot</span></div>
      <p style="color:#CFE2E6;font-size:20px;margin-top:16px">The real-world pilot has not started yet.</p>
    </div>
    <div class="card"><div class="label" style="font-size:15px">What we need to prove</div>
      <ul class="clean" style="margin-top:12px">{''.join(f"<li style='font-size:22px'>{x}</li>" for x in prove)}</ul></div>
  </div>
</div>
<div style="margin-top:90px" class="label">What's next</div>
<h2 style="max-width:1100px">Not building more — testing what we built.</h2>
<div style="display:flex;align-items:center;gap:12px;margin-top:44px">
  {''.join(f'<div style="flex:1;height:110px;border-radius:24px;background:{["#46BAAF","#399391","#1E6261","#184771","#0F2E4A"][i]};color:#fff;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:25px;text-align:center;padding:0 10px">{t}</div>' + (icon('arrow',34,'#399391',3) if i<4 else '') for i,t in enumerate(loop))}
</div>
<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:24px;margin-top:44px">
  <div class="card" style="padding:34px"><span class="chip" style="background:#FBF0D9;color:#9A6B12;font-size:16px">V1</span><p style="font-size:20px;margin-top:16px">Visit types with their own length · doctor photo · governorate field · edit an appointment · show/hide clinic phone</p></div>
  <div class="card" style="padding:34px"><span class="chip" style="background:#E2F3E4;color:#2F7A3A;font-size:16px">V2</span><p style="font-size:20px;margin-top:16px">Full "My appointments" screen · choose an exact time · more than one working shift per day</p></div>
  <div class="card" style="padding:34px"><span class="chip" style="background:#E3EAF3;color:var(--blue);font-size:16px">EXPLORING</span><p style="font-size:20px;margin-top:16px">AI-assisted pre-diagnosis to estimate appointment length and prepare the doctor — not confirmed yet</p></div>
</div>
{foot('11','Next Steps')}"""


# ----------------------------------------------------------------------------- 12 closing
@section("12_closing", 1120, "dark")
def closing():
    return f"""
<div style="position:absolute;right:-200px;top:-200px;width:900px;height:900px;border-radius:50%;background:radial-gradient(circle,rgba(70,186,175,.28),transparent 62%)"></div>
<div style="font-family:Georgia,serif;font-size:260px;line-height:.75;color:var(--teal-l);margin-top:30px">&ldquo;</div>
<p style="font-size:38px;line-height:1.45;color:#fff;max-width:1060px;font-weight:300;margin-top:10px">Don't wait for everything to be perfect before you start. Sometimes the simplest problem we see in our daily life can be the start of a project with <b style="color:var(--teal-l)">real impact.</b></p>
<p style="margin-top:26px;font-size:22px;color:#9FB9C6;font-weight:700;letter-spacing:.14em">— THE MEDLINK TEAM</p>
<div style="position:absolute;left:110px;right:110px;bottom:110px;display:flex;align-items:flex-end;justify-content:space-between">
  <div style="background:#fff;border-radius:30px;padding:30px 40px"><img src="{LOGO}" style="width:260px;display:block"></div>
  <div style="text-align:right"><div style="font-weight:900;font-size:64px;color:#fff">Thank you</div><div style="font-weight:700;font-size:26px;color:var(--teal-l);margin-top:6px">medlink-sy.com</div></div>
</div>"""


def page(key):
    height, cls, fn = SECTIONS[key]
    return (f'<!doctype html><html><head><meta charset="utf-8"><style>{CSS} html,body{{height:{height}px}}'
            f'</style></head><body><div class="sec {cls}" style="height:{height}px">{fn()}</div></body></html>'), height


def chrome():
    for c in CHROME:
        if os.path.exists(c):
            return c
    raise SystemExit("Chrome/Edge not found")


def render(key):
    html, h = page(key)
    SEC.mkdir(exist_ok=True); OUT.mkdir(exist_ok=True)
    f = SEC / f"{key}.html"
    f.write_text(html, encoding="utf-8")
    png = OUT / f"{key}.png"
    subprocess.run([chrome(), "--headless=new", "--disable-gpu", "--hide-scrollbars", "--allow-file-access-from-files",
                    "--force-device-scale-factor=1", "--virtual-time-budget=4000",
                    f"--window-size={W},{h}", f"--screenshot={png}", f.as_uri()],
                   check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    print(png)


if __name__ == "__main__":
    keys = [k for k in SECTIONS if not sys.argv[1:] or any(k.startswith(a) for a in sys.argv[1:])]
    for k in keys:
        render(k)
