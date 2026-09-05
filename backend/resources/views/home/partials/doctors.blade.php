{{--
    Participating doctors.

    Every row comes from DoctorDirectoryService::publicDirectory() as a plain
    array carrying only name, specialization and clinic locations — no Eloquent
    model reaches this view, so no sensitive doctor field can be rendered here
    even by accident.
--}}
<section id="doctors" class="ml-section" data-ml-doctors>
    <div class="ml-shell">
        <div class="ml-section-head">
            <span class="ml-eyebrow">الأطباء المشاركون</span>
            <h2 class="ml-heading">أطباء وعيادات تعمل بنظام ميدلينك</h2>
            <p class="ml-lede">قائمة تتوسّع باستمرار من الأطباء الذين اختاروا تنظيم دور مرضاهم بشكل مريح وواضح.</p>
        </div>

        @forelse ($doctorPages as $pageIndex => $doctors)
            <div class="ml-grid ml-grid--doctors" data-ml-doctors-page @if ($pageIndex > 0) hidden @endif>
                @foreach ($doctors as $doctor)
                    <article class="ml-doctor">
                        <div class="ml-doctor__avatar" aria-hidden="true"><i class="bi bi-person"></i></div>
                        <div class="ml-doctor__body">
                            <h3 class="ml-doctor__name">{{ $doctor['name'] }}</h3>

                            @if ($doctor['specialization'] !== null)
                                <div class="ml-doctor__specialty">{{ $doctor['specialization'] }}</div>
                            @endif

                            @if ($doctor['locations'] !== [])
                                <div class="ml-doctor__locations">
                                    @foreach ($doctor['locations'] as $location)
                                        <div class="ml-doctor__location">
                                            <i class="bi bi-geo-alt" aria-hidden="true"></i>{{ $location }}
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @empty
            <div class="ml-empty">
                <div class="ml-empty__icon" aria-hidden="true"><i class="bi bi-person-plus"></i></div>
                <h3 class="ml-empty__title">قائمة الأطباء قيد التحديث</h3>
                <p class="ml-empty__text">
                    نعمل حاليًا على انضمام أطباء وعيادات جديدة إلى ميدلينك. تواصل معنا لتكون عيادتك من الأوائل.
                </p>
            </div>
        @endforelse

        {{-- Controls exist only when there is a second page to reach. --}}
        @if (count($doctorPages) > 1)
            <div class="ml-doctors__controls">
                <button type="button" class="ml-doctors__arrow" data-ml-doctors-prev aria-label="الأطباء السابقون">
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                </button>
                <span class="ml-doctors__status" data-ml-doctors-status>1 / {{ count($doctorPages) }}</span>
                <button type="button" class="ml-doctors__arrow" data-ml-doctors-next aria-label="الأطباء التاليون">
                    <i class="bi bi-chevron-left" aria-hidden="true"></i>
                </button>
            </div>
        @endif
    </div>
</section>
