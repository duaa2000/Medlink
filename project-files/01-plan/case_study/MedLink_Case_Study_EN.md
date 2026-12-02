# MedLink — Behance Case Study (English copy)

> Simple English, section by section, in the order of the case study.
> Every fact comes from the team's own material: the story answers, the project features form,
> the user stories, the project presentation and medlink-sy.com.
> Text in [square brackets] is missing information — fill it in or delete the line.
> "Visual" lines are notes for the design, not text to publish.

---

## 0. Cover

**MedLink**
From unpredictable waiting to a clear appointment and a clear turn.

Clinic queue management & appointment booking · Patient app + Clinic staff app
[Your role, e.g. UI/UX Designer] · [Year: 2026] · Syria

*Visual: logo, two phones (patient app + secretary app), brand teal background.*

---

## 1. How it started

Our idea started from a problem we all live with: **long waiting in doctors' clinics.**

When we visited clinics and talked to doctors and secretaries, we found that the problem is
not only on the patient's side. The staff who organize the appointments suffer too.
That is where MedLink started.

---

## 2. The Problem — A waiting room with no clock

Imagine going to the doctor and not knowing when you will go in.

**For patients**
- Waiting can last **6 hours or more** inside the clinic.
- No exact time for the examination, so the whole day is lost.
- Arguments between patients about whose turn it is.
- It is even harder for elderly people, children and employees.

**For clinic staff**
- Too many phone calls and questions: "When is my turn?"
- A crowded clinic.
- Appointments organized on paper.

**Problem statement**
Patients don't know when they will actually go in, so they wait for hours.
Clinics manage the day's queue on paper, so staff are under constant pressure.

---

## 3. The Mission

Help the patient book an appointment, know their place in the queue and their expected
time to go in — and help the clinic manage the waiting list without paper.

*Visual: two photos side by side — "The Problem" (crowded waiting room) / "The Mission" (patient relaxed at home checking the app). Use free photos (Unsplash / Pexels).*

---

## 4. Research — How we knew the problem was real

**Stage 1:** We visited **7 clinics in Rural Damascus** to study the problems that really exist.
**Stage 2:** We focused on clinics known for heavy patient pressure, to understand waiting more deeply.

**What we found:** long waiting and not knowing when you will go in were the most repeated problems.

| Patients | Secretaries | Doctors |
|---|---|---|
| Long waiting | Pressure and many questions about entry time | Need better organization of patient flow inside the clinic |
| Unclear entry time | | |
| Hard to plan their day | | |

What we found in the clinics became the base of the solution.

---

## 5. Who are our users?

- **Patient** — searches for a doctor, books an appointment, and follows their turn and expected time.
- **Secretary** — manages the patients' order, queue updates and notifications.
- **Doctor** — decides to adopt the system in the clinic.
- **Health authorities** — a possible future role in helping MedLink grow (not a current partnership).

*Visual: three round avatars (Patient · Secretary · Doctor), like the reference.*

---

## 6. Design Process — How the solution grew from research

1. **First idea** — a different picture of the solution.
2. **Field visits** — understanding how clinics really work.
3. **Real needs** — feedback from patients, doctors and secretaries.
4. **Flexible solution** — building the system around reality.
5. **Pilot stage** — two doctors agreed to try MedLink.

**One need that changed the solution:** a doctor suggested booking through the app with an
optional payment, to help confirm the appointment.

**Result:** we didn't build a ready-made system and then look for a problem.
We designed a flexible system that fits the clinic's reality and needs.

*Visual: a curved path with 5 numbered stops, like the reference's design-process illustration.*

---

## 7. Planning — From idea to a clear scope

- Defined the problem and the target users (patient + clinic secretary).
- Split the features into three phases: **MVP / V1 / V2**, with a colour code.
- Wrote the **MVP User Stories** document (19 patient stories + full secretary stories).
- Planned **7 patient screens and 6 secretary screens**, each with its own user flow.
- Wrote the **SRS v1.0** with **60+ functional requirements**.

**The core path we had to prove:** Book → Notify → Track the queue → Manage the queue.

---

## 8. Patient Journey — From start to finish

1. **Search** — finds the doctor they want.
2. **Learn** — sees the doctor's details: specialty, fee, working hours, notes.
3. **Book** — picks the nearest available appointment or a day.
4. **Confirm** — gets a booking confirmation.
5. **Track** — sees their number in the queue.
6. **Arrive** — knows their expected time to go in.

*Visual: 6 small icons in a row with the patient app screens under them.*

---

## 9. The Solution — MedLink

One system that connects the patient with the clinic, to organize booking and the queue
and make the entry time clearer. Patient app, staff app and clinic dashboard — all connected in real time.

### Patient App
- **Simple login** — full name and phone number only. Easy for elderly users.
- **OTP verification** — a code by SMS makes sure the phone number is real.
- **Find a doctor** — search by name; each doctor card shows specialty, fee, contact number, working hours and notes.
- **Book in one screen** — "nearest available appointment" or choose a day; the system sets the time.
- **Booking confirmed** — booking number, date and time, and a reminder that updates will come by SMS.
- **Today's appointment card** — at the top of the home screen, with "Track my turn" and "Cancel".
- **Live queue tracking** — your number, the number now being examined, and your expected time to go in. Updates live, no refresh.
- **Notifications** — reminders, delays, postponements and cancellations, without a phone call.

### Secretary App
- **Clinic setup** — examination fee and notes for patients.
- **Appointment settings** — daily capacity, booking window and standard appointment length.
- **Weekly schedule** — turn each day on or off and set its hours once.
- **Today's dashboard** — the date, the number of bookings, and the patient being examined now with an "Examination finished" button.
- **Today's queue** — in order, with quick actions: Cancel · Postpone · Examine now.
- **Postpone appointments** — one or many, to another hour or another day.
- **Add a patient** — for phone bookings and walk-ins, with a date and an optional time.
- **Appointment table** — move between days, search a patient by name or phone, see every appointment and its status.

### Built-in quality
- Live sync between the patient app and the secretary's queue.
- No double booking, even when two people book the same slot at the same moment.
- Full Arabic and right-to-left support on every screen.
- Works on phones, tablets and laptops (web platform for the secretary).

---

## 10. Feature highlights (one screen + two lines each)

**Live queue tracking**
Know your number and your expected time. Wait wherever you like and arrive close to your turn.

**Book in under a minute**
Choose a doctor, choose the nearest appointment or a day, confirm with one tap.

**Today's queue for the secretary**
The current patient, the next patients and quick actions — all on one screen.

**Postpone without losing patients**
If the doctor is late or there is an emergency, move one appointment or the whole day.

**Add a patient by phone**
Phone bookings and walk-ins live in the same system as app bookings.

**Instant notifications**
Patients hear about reminders, delays and changes before anyone has to call.

---

## 11. Style Guide

**Typography** — Tajawal (Arabic & Latin) · Bold · ExtraBold · Light
**Colours**
| Role | Hex |
|---|---|
| Deep navy (headers, primary buttons) | #0F2E4A |
| Blue | #184771 |
| Dark teal | #1E6261 |
| Teal | #399391 |
| Light teal | #46BAAF |
| Mist (backgrounds) | #E5F5F4 |

**Appointment states** — Booked · Postponed · Called · In the room · Completed · No-show · Cancelled
[confirm the exact state colours used in the app]

**UI kit** — buttons, input fields, toggles, date chips, time chips, doctor card, queue row, status badges.
**Layout** — right-to-left, mobile grid [4 columns · 16 px margin — confirm from Figma].

*Visual: same layout as the reference style-guide board.*

---

## 12. Where we are now

**Built**
- Patient app
- Secretary app
- Booking and queue tracking
- Expected time
- Notifications
- Responsive system for different screens
- Website: medlink-sy.com

**Now:** two doctors agreed to start the pilot. The real-world pilot has not started yet.

**What we need to prove**
- Booking and tracking are easy.
- The expected time is accurate.
- Managing the queue is easy.
- The system fits the clinic's real workflow.

---

## 13. What's next

The next step is not building more — it is **testing what we built in the real world.**

**Pilot:** Test → Feedback & data → Improve → Re-test → Grow.

Then we will expand MedLink to more clinics and medical centres, using feedback from doctors,
secretaries and patients.

**Coming later (roadmap)**
- **V1:** visit types (new visit / follow-up / consultation) with their own length, doctor photo, governorate field, edit an appointment, show/hide the clinic phone number.
- **V2:** full "My appointments" screen, choosing an exact time, more than one working shift per day.
- **Exploring:** AI-assisted pre-diagnosis to estimate appointment length and prepare the doctor — not confirmed yet.

---

## 14. The team & support

[Team members and roles — the plan lists: team lead, UI/UX designer, backend developer,
mobile developer, documentation lead. Add names.]

[Innovation centre name] — [what it gave you: mentoring / training / workspace / funding].

**Tools:** Figma · Flutter · Laravel · real-time sync · SMS gateway [confirm]

---

## 15. Closing

"Don't wait for everything to be perfect before you start. Sometimes the simplest problem we
see in our daily life can be the start of a project with real impact. Start, learn from the
experience, and don't be afraid of challenges." — MedLink team

**MedLink** — From unpredictable waiting to a clear appointment and a clear turn.
medlink-sy.com

---

### Notes for the designer
- No testimonials: the pilot hasn't started, so there are no real user quotes yet. Add them after the pilot.
- No invented numbers: use only "7 clinics visited", "2 doctors for the pilot", "13 screens", "60+ requirements", "19 user stories".
- Patient screenshots include Android status/navigation bars — export clean screens from Figma for the mockups if possible.
