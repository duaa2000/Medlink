#!/usr/bin/env python3
"""
خادم وهمي محلي بسيط للتحقق السريع من أن كود تطبيق السكرتارية سليم —
بلا Docker، بلا قاعدة بيانات، بلا أي تبعية خارجية (مكتبة Python القياسية
فقط). يُرجع ردودًا بنفس شكل STAFF_API_DOCS.md/API_staff_clinic_login_DOCS
الحقيقي تمامًا، لتفريغ الشك بين "التطبيق نفسه معطوب" و"حسابي/سيرفري معطوب".

الاستخدام:
    python tools/mock_server.py
    (ثم في تشغيل التطبيق):
    flutter run --dart-define=MEDLINK_API_BASE_URL=http://10.0.2.2:8000   # محاكي Android
    flutter run --dart-define=MEDLINK_API_BASE_URL=http://localhost:8000  # Chrome/iOS Simulator

بيانات الدخول الوهمية: أي رقم هاتف سوري صحيح الشكل (09xxxxxxxx) + أي
كلمة سر أرقام فقط — يقبل كل شيء، فالهدف اختبار الشيفرة لا التحقق الحقيقي.

يغطي فقط ما يكفي لرؤية: تسجيل الدخول → الرئيسية (بمريض واحد في الطابور)
→ الإعدادات → الجدول الأسبوعي → الإشعارات. لا يغطي التأجيل أو معاينة
الآن أو إضافة مريض فعليًا — إن احتجت تجربتها فعليًا فالمسار الوحيد هو
Docker محلي أو حساب حقيقي على medlink-sy.com.
"""

import json
import sys
from datetime import datetime, timedelta
from http.server import BaseHTTPRequestHandler, HTTPServer

# ترميز الطرفية الافتراضي على ويندوز (cp1252) لا يعرض العربية — يُجبَر UTF-8
# صراحةً بدل الاعتماد على متغيّر بيئة PYTHONIOENCODING قد يُنسى.
sys.stdout.reconfigure(encoding="utf-8")

TODAY = datetime.now().strftime("%Y-%m-%d")
NOW = datetime.now()


def envelope(data, message=None):
    return {"success": True, "message": message, "data": data, "errors": None}


ROUTES_GET = {
    "/api/v1/staff/me": lambda: envelope(
        {
            "id": 1,
            "full_name": "موظفة تجريبية",
            "phone": "0912121212",
            "role": "secretary",
            "status": "active",
            "clinic": {
                "clinic_id": 1,
                "address_text": "عنوان تجريبي",
                "timezone": "Asia/Damascus",
            },
            "doctor": {"id": 1, "full_name": "د. تجريبي"},
        }
    ),
    "/api/v1/staff/clinics/1/settings": lambda: envelope(
        {
            "clinic_id": 1,
            "doctor": {"id": 1, "full_name": "د. تجريبي"},
            "governorate": {"id": 1, "code": "Damascus", "name_ar": "دمشق"},
            "address_text": "عنوان تجريبي",
            "latitude": None,
            "longitude": None,
            "contact_phone": "0112223344",
            "show_phone_to_patients": True,
            "timezone": "Asia/Damascus",
            "examination_fee": "50000.00",
            "patient_notes": "يرجى الحضور قبل الموعد بعشر دقائق.",
            "standard_appointment_duration_minutes": 15,
            "advance_booking_window_days": 7,
            "daily_booking_enabled": True,
            "daily_booking_opens_minutes_before": 90,
            "daily_booking_opens_at": "08:00",
            "daily_booking_opens_days_before": 0,
            "daily_booking_closes_minutes_before": 30,
            "allow_patient_time_selection": False,
            "status": "active",
        }
    ),
    "/api/v1/staff/schedule-templates": lambda: envelope(
        {
            "items": [
                {
                    "id": 1,
                    "day_of_week": "sunday",
                    "start_time": "09:00",
                    "end_time": "14:00",
                    "max_patients": 20,
                    "advance_booking_quota": 15,
                }
            ]
        }
    ),
    f"/api/v1/staff/sessions/by-date/{TODAY}": lambda: envelope(
        {
            "id": 1,
            "clinic_id": 1,
            "schedule_template_id": 1,
            "session_date": TODAY,
            "start_time": "09:00",
            "end_time": "14:00",
            "status": "open",
            "is_past_planned_end": False,
            "planned_start_at": NOW.replace(
                hour=9, minute=0, second=0
            ).isoformat() + '+03:00',
            "actual_started_at": None,
            "is_started": False,
            "delay_minutes": 0,
            "can_start": True,
            "capacity": {
                "max_patients": 20,
                "booked_count": 1,
                "remaining_capacity": 19,
                "advance_booking_quota": 15,
                "advance_count": 1,
                "daily_count": 0,
                "remaining_advance_quota": 14,
                "over_capacity_count": 0,
            },
        }
    ),
    "/api/v1/staff/sessions/1/visits": lambda: envelope(
        {
            "session": {
                "id": 1,
                "session_date": TODAY,
                "start_time": "09:00",
                "end_time": "14:00",
                "status": "open",
            },
            "ordering": "internal_queue_number_asc",
            "current_patient": None,
            "items": [
                {
                    "id": 9001,
                    "internal_queue_number": 1000,
                    "queue_number": 1,
                    "expected_time": (NOW + timedelta(minutes=20)).isoformat() + '+03:00',
                    "status": "booked",
                    "patient": {
                        "id": 501,
                        "full_name": "مريض تجريبي",
                        "phone": "0999888777",
                        "gender": "male",
                        "date_of_birth": None,
                    },
                    "attendee_name": None,
                    "booking_channel": "advance",
                    "is_over_capacity": False,
                    "booked_by_staff": None,
                    "booked_at": NOW.isoformat() + '+03:00',
                    "checked_in_at": None,
                    "called_at": None,
                    "started_at": None,
                    "ended_at": None,
                    "cancellation_reason": None,
                }
            ],
            "counts": {
                "total": 1,
                "booked": 1,
                "completed": 0,
                "in_progress": 0,
                "no_show": 0,
                "cancelled": 0,
                "deferred": 0,
            },
        }
    ),
    "/api/v1/staff/notifications": lambda: envelope(
        {
            "items": [],
            "pagination": {
                "current_page": 1,
                "per_page": 20,
                "total": 0,
                "last_page": 1,
                "has_more": False,
            },
        }
    ),
}


class Handler(BaseHTTPRequestHandler):
    def _send_json(self, payload, status=200):
        body = json.dumps(payload).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, fmt, *args):
        print(f"  {self.command} {self.path} -> ", end="")

    # ------------------------------------------------------------------
    def do_POST(self):
        if self.path == "/api/staff/auth/login":
            print("200 (دخول وهمي ناجح)")
            self._send_json(
                {
                    "message": "تم تسجيل الدخول بنجاح.",
                    "token_type": "Bearer",
                    "access_token": "mock-access-token",
                    "token": "mock-access-token",
                    "expires_in": 3600,
                    "refresh_token": "mock-refresh-token",
                    "refresh_expires_in": 2592000,
                    "staff": {
                        "id": 1,
                        "clinic_id": 1,
                        "doctor_id": 1,
                        "role": "secretary",
                        "full_name": "موظفة تجريبية",
                        "phone": "0912121212",
                        "status": "active",
                        "is_active": True,
                    },
                }
            )
            return

        if self.path == "/api/auth/logout":
            print("200 (خروج وهمي)")
            self._send_json({"message": "تم تسجيل الخروج بنجاح."})
            return

        if self.path == "/api/v1/staff/events/ticket":
            print("200 (تذكرة SSE وهمية)")
            self._send_json(envelope({"ticket": "mock-ticket", "expires_in": 60}))
            return

        # أي POST آخر (بدء جلسة، معاينة الآن، تأجيل...) غير مُغطًّى هنا.
        print("501 (غير مُغطًّى في الخادم الوهمي)")
        self._send_json(
            {
                "success": False,
                "message": "غير مدعوم في الخادم الوهمي — استخدم Docker المحلي أو السيرفر الحقيقي.",
                "data": None,
                "errors": {"code": "SERVER_ERROR", "details": {}},
            },
            status=501,
        )

    def do_PATCH(self):
        self.do_POST()

    # ------------------------------------------------------------------
    def do_GET(self):
        path = self.path.split("?")[0]
        handler = ROUTES_GET.get(path)
        if handler:
            print("200")
            self._send_json(handler())
            return

        print("404 (غير مُغطًّى)")
        self._send_json(
            {
                "success": False,
                "message": "غير موجود في الخادم الوهمي.",
                "data": None,
                "errors": {"code": "NOT_FOUND", "details": {}},
            },
            status=404,
        )


if __name__ == "__main__":
    port = 8000
    print(f"خادم وهمي يعمل على http://localhost:{port}")
    print("للمحاكي: --dart-define=MEDLINK_API_BASE_URL=http://10.0.2.2:8000")
    print("لإيقافه: Ctrl+C\n")
    HTTPServer(("0.0.0.0", port), Handler).serve_forever()
