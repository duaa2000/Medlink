{{-- Static call to action only: there is no doctor self-registration, by design. --}}
<section id="join" class="ml-join">
    <div class="ml-join__card">
        <div>
            <span class="ml-join__pill"><i class="bi bi-briefcase-medical" aria-hidden="true"></i>للأطباء والعيادات</span>
            <h2 class="ml-join__heading">انضم إلى ميدلينك ونظّم دور مرضاك</h2>
            <p class="ml-join__text">
                لا يوجد تسجيل ذاتي أو نموذج تسجيل عام للأطباء. لفتح حساب لعيادتك، تواصل مع فريق ميدلينك مباشرةً وسنقوم بإنشاء حساب الطبيب والكادر وإعداد جدول العيادة من طرفنا.
            </p>
        </div>

        <div class="ml-join__steps">
            @foreach ([
                ['icon' => 'bi-1-circle', 'text' => 'تواصل معنا عبر البريد أو الهاتف وأخبرنا باسم العيادة والاختصاص.'],
                ['icon' => 'bi-2-circle', 'text' => 'ننشئ حساب الطبيب والكادر ونضبط أوقات العمل وسياسة الحجز.'],
                ['icon' => 'bi-3-circle', 'text' => 'تبدأ عيادتك باستقبال الحجوزات وإدارة الطابور من اليوم الأول.'],
            ] as $step)
                <div class="ml-join__step">
                    <i class="bi {{ $step['icon'] }}" aria-hidden="true"></i>
                    <div>{{ $step['text'] }}</div>
                </div>
            @endforeach

            <a href="#contact" class="ml-join__cta">
                <i class="bi bi-chat-dots" aria-hidden="true"></i>تواصل معنا للانضمام
            </a>
        </div>
    </div>
</section>
