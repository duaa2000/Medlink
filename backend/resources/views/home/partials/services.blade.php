<section id="services" class="ml-section ml-section--grey">
    <div class="ml-shell">
        <div class="ml-services__head">
            <div>
                <span class="ml-eyebrow">خدماتنا</span>
                <h2 class="ml-heading">منظومة واحدة تخدم المريض والعيادة معًا</h2>
            </div>
            <p class="ml-services__note">تطبيق للمريض، تطبيق للطبيب والكادر، ولوحة تحكّم للعيادة — كلها متصلة في الوقت الحقيقي.</p>
        </div>

        <div class="ml-grid ml-grid--services">
            @foreach ([
                ['icon' => 'bi-calendar2-check', 'tone' => 'teal', 'title' => 'حجز المواعيد للمرضى', 'text' => 'اختر طبيبك واحجز موعدك في أقل من دقيقة، واحصل على رقم دورك ووقت لموعدك.'],
                ['icon' => 'bi-activity', 'tone' => 'teal-dark', 'title' => 'تتبّع الدور لحظيًا', 'text' => 'اعرف كم بقي أمامك ومتى تنطلق إلى العيادة — راحة نفسية بدل الترقّب.'],
                ['icon' => 'bi-columns-gap', 'tone' => 'navy', 'title' => 'لوحة تحكّم للعيادة والكادر', 'text' => 'إدارة الجدول والحجوزات وطابور اليوم من مكان واحد، فينضبط سير العمل ويرتاح الكادر.'],
                ['icon' => 'bi-bell-fill', 'tone' => 'gold', 'title' => 'إشعارات فورية', 'text' => 'تنبيه المريض عند اقتراب دوره أو تغيّر موعده أو حدوث تأخير بالمواعيد، فتقلّ حالات التأخّر والغياب.'],
                ['icon' => 'bi-clock-history', 'tone' => 'deep', 'title' => 'الوصول لمعلومات العيادات وأوقات الدوام', 'text' => 'اطّلع على معلومات العيادة كاملةً — الموقع، رقم التواصل، كلفة المعاينة وأوقات دوام الطبيب.'],
            ] as $service)
                <div class="ml-service">
                    <div class="ml-service__icon ml-service__icon--{{ $service['tone'] }}" aria-hidden="true"><i class="bi {{ $service['icon'] }}"></i></div>
                    <h3 class="ml-service__title">{{ $service['title'] }}</h3>
                    <p class="ml-service__text">{{ $service['text'] }}</p>
                </div>
            @endforeach
        </div>
    </div>
</section>
