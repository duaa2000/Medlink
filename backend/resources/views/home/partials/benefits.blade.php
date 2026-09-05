<section id="benefits" class="ml-section">
    <div class="ml-shell">
        <div class="ml-section-head ml-section-head--wide">
            <span class="ml-eyebrow">لماذا ميدلينك؟</span>
            <h2 class="ml-heading">وقتك أثمن من أن تضيعه بالانتظار الطويل</h2>
            <p class="ml-lede">حوّلنا الازدحام في العيادات إلى تجربة مريحة ومنظّمة، تعرف الوقت المتوقع لموعدك، وتتابع مع يحدث في العيادة عن بعد، لتصل في وقت مناسب.</p>
        </div>

        <div class="ml-grid ml-grid--benefits">
            @foreach ([
                ['icon' => 'bi-person-check', 'title' => 'لن تفقد مكانك في الدور', 'text' => 'رقم دورك محفوظ باسمك من لحظة الحجز، ولا يمكن لأحد أن يتقدّم عليك.'],
                ['icon' => 'bi-hourglass-split', 'title' => 'اعرف متى دورك', 'text' => 'وقت متوقّع يتحدّث تلقائيًا مع سير العمل في العيادة، فتخطّط يومك بثقة.'],
                ['icon' => 'bi-sofa', 'title' => 'لا ساعات مهدورة في الانتظار', 'text' => 'انتظر حيث تريد، وتوجّه إلى العيادة قبل دورك بقليل فقط.'],
                ['icon' => 'bi-broadcast-pin', 'title' => 'متابعة مباشرة للطابور', 'text' => 'شاهد الدور يتقدّم لحظة بلحظة على شاشة هاتفك، دون مكالمات ولا استفسارات.'],
                ['icon' => 'bi-bell', 'title' => 'تنبيهات فورية تصلك أولًا', 'text' => 'إشعار عند اقتراب دورك وعند أي تغيير في الموعد، فلا تفوتك زيارتك.'],
                ['icon' => 'bi-shield-check', 'title' => 'عدالة وشفافية كاملة', 'text' => 'ترتيب واضح للجميع وسجلّ دقيق للحجوزات.'],
            ] as $benefit)
                <div class="ml-card">
                    <div class="ml-card__icon" aria-hidden="true"><i class="bi {{ $benefit['icon'] }}"></i></div>
                    <h3 class="ml-card__title">{{ $benefit['title'] }}</h3>
                    <p class="ml-card__text">{{ $benefit['text'] }}</p>
                </div>
            @endforeach
        </div>
    </div>
</section>
