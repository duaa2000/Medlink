<section id="home" class="ml-hero">
    <div class="ml-hero__inner">
        <div class="ml-hero__copy">
            <span class="ml-hero__pill">
                <span class="ml-hero__dot" aria-hidden="true"></span>
                نظام لإدارة المواعيد والدور في العيادات
            </span>

            <h1 class="ml-hero__title">وداعًا للازدحام في العيادات<br>والانتظار الطويل</h1>

            <p class="ml-hero__text">
                مع <strong>ميدلينك</strong>&nbsp;يمكنك متابعة تقدّم الدور في العيادة لحظة بلحظة، لتصل إلى العيادة في وقت مناسب قريب من وقت دخولك بلا ساعات ضائعة في غرفة الانتظار.
            </p>

            <div class="ml-hero__actions">
                <a href="{{ route('patient.login') }}" class="ml-btn ml-btn--primary">
                    <i class="bi bi-box-arrow-in-left" aria-hidden="true"></i>ابدأ الآن عبر الويب
                </a>

                {{-- Not a link: the app has no store listing yet. --}}
                <span role="button" aria-disabled="true" class="ml-btn ml-btn--soon">
                    <i class="bi bi-download" aria-hidden="true"></i>حمّل التطبيق
                    <span class="ml-badge-soon">قريبًا</span>
                </span>

                <a href="#join" class="ml-btn ml-btn--ghost">
                    <i class="bi bi-hospital" aria-hidden="true"></i>طبيب أو عيادة؟ تواصل معنا
                </a>
            </div>

            <div class="ml-hero__points">
                <span class="ml-hero__point"><i class="bi bi-check-circle-fill" aria-hidden="true"></i><span>متابعة مباشرة للدور في العيادة</span></span>
                <span class="ml-hero__point"><i class="bi bi-check-circle-fill" aria-hidden="true"></i><span>تنبيهات فورية</span></span>
                <span class="ml-hero__point"><i class="bi bi-check-circle-fill" aria-hidden="true"></i><span>الوصول لمعلومات الأطباء وأوقات الدوام بكل سهولة</span></span>
                <span class="ml-hero__point"><i class="bi bi-check-circle-fill" aria-hidden="true"></i><span>معرفة آلية استقبال المواعيد عند الطبيب وحجز موعد عن بعد</span></span>
            </div>
        </div>

        <div class="ml-hero__art">
            <div class="ml-hero__glow" aria-hidden="true"></div>

            <div class="ml-phone" data-ml-phone>
                <div class="ml-phone__notch" aria-hidden="true"></div>
                <div class="ml-phone__screen">
                    <img src="{{ asset('images/home/app-1.png') }}" alt="شاشة تطبيق ميدلينك — تفاصيل الطبيب والعيادة" class="ml-phone__shot is-active" data-ml-shot>
                    <img src="{{ asset('images/home/app-2.png') }}" alt="شاشة تطبيق ميدلينك — حجز موعد" class="ml-phone__shot" data-ml-shot>
                    <img src="{{ asset('images/home/app-3.png') }}" alt="شاشة تطبيق ميدلينك — تأكيد الحجز" class="ml-phone__shot" data-ml-shot>

                    <div class="ml-phone__dots" aria-hidden="true">
                        <span class="is-active" data-ml-shot-dot></span>
                        <span data-ml-shot-dot></span>
                        <span data-ml-shot-dot></span>
                    </div>
                </div>
            </div>

            <div class="ml-hero__ticket">
                <div class="ml-hero__ticket-icon" aria-hidden="true"><i class="bi bi-person-badge"></i></div>
                <div>
                    <div class="ml-hero__ticket-label">دورك الآن</div>
                    <div class="ml-hero__ticket-value">رقم ٧ · بعد ١٥ دقيقة</div>
                </div>
            </div>
        </div>
    </div>
</section>
