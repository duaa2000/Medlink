<header class="ml-header">
    <div class="ml-header__inner">
        <a href="#home" class="ml-header__logo">
            <img src="{{ asset('images/home/medlink-logo.png') }}" alt="ميدلينك">
        </a>

        <nav class="ml-nav">
            <a href="#home" class="is-active">الرئيسية</a>
            <a href="#services">خدماتنا</a>
            <a href="#benefits">المزايا</a>
            <a href="#doctors">الأطباء</a>
            <a href="#vision">رؤيتنا</a>
            <a href="#contact">تواصل معنا</a>
        </nav>

        <div class="ml-header__cta">
            <a href="{{ route('patient.login') }}" class="ml-btn ml-btn--sm ml-btn--primary">
                <i class="bi bi-box-arrow-in-left" aria-hidden="true"></i>تسجيل الدخول
            </a>

            {{-- Not a link: the app has no store listing yet. --}}
            <span role="button" aria-disabled="true" title="سيتوفر التطبيق قريبًا" class="ml-btn ml-btn--sm ml-btn--soon">
                <i class="bi bi-download" aria-hidden="true"></i>حمّل التطبيق
                <span class="ml-badge-soon">قريبًا</span>
            </span>
        </div>
    </div>
</header>
