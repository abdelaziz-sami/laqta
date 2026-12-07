<?php
/**
 * إعدادات الموقع. أي قيمة هنا ممكن تتغير من متغيرات البيئة (env) من غير تعديل الملف،
 * وده أنسب لو الاستضافة بتسمح بإضافة متغيرات من لوحة التحكم.
 */
return [
    // اسم الموقع كما يظهر في الصفحات
    'app_name'      => 'لقطة',
    'tagline'       => 'ارفع فيديو، وطلع منه ستيكر وكليب بالصوت ونسخة مربعة للواتساب.',

    // مكان التخزين (خارج مجلد الويب). لازم يكون قابل للكتابة.
    // تقدر تغيّره بـ CLIP_STORAGE أو تحطه في مسار تاني على السيرفر.
    'storage'       => dirname(__DIR__) . '/storage',

    // مسارات البرامج. لو ffmpeg مش في PATH حط المسار الكامل هنا أو في FFMPEG_BIN.
    'ffmpeg'        => 'ffmpeg',
    'ffprobe'       => 'ffprobe',

    // الـ PHP اللي بيشغّل العامل في الخلفية (عادةً نفس نسخة الموقع)
    'php_bin'       => PHP_BINARY,

    // حدود الرفع
    'max_upload_bytes'  => 40 * 1024 * 1024,    // 40 ميجا (مناسب لخطة Render المجانية)
    'max_duration_sec'  => 120,                 // أطول فيديو مقبول: دقيقتين
    'min_duration_sec'  => 1.0,

    // شكل المخرجات (نفس أرقام بوت التليجرام)
    'clip_length'       => 8.0,          // طول اللقطة المختارة بالثواني
    'sticker_seconds'   => 3.0,
    'sticker_fps'       => 30,
    'sticker_max_bytes' => 256 * 1024,
    'square_seconds'    => 10.0,
    'square_max_bytes'  => 500 * 1024,
    'clip_width'        => 720,
    'clip_height'       => 1280,

    // عدد اللقطات البديلة المتاحة ("لقطة تانية")
    'candidates'        => 5,

    // التنظيف: بعد كام ساعة يتمسح الفيديو والمخرجات
    'keep_hours'        => 2,
    // الفيديو الأصلي بيتحفظ ساعة بس (عشان "لقطة تانية" من غير رفع تاني)
    'source_keep_hours' => 1,

    // مفتاح الـ API. لو اتظبط، كل طلبات api.php لازم تبعت X-Api-Key.
    // سيبه فاضي لو الموقع مش محتاج يفتح الـ API لغيره.
    'api_key'           => getenv('CLIP_API_KEY') ?: '',

    // حدود الاستخدام
    'max_jobs_per_hour' => 8,   // من نفس الـ IP
    'max_queued'        => 6,   // إجمالي الطلبات المنتظرة في الطابور

    // خيوط ffmpeg (سيبها صغيرة على الاستضافة المشتركة)
    'threads'           => 2,

    // جرّب تشغيل العامل من نفس الطلب (exec). لو الدالة مقفولة، استخدم cron.
    'spawn'             => true,

    // ---------- يوتيوب (المفتاح) ----------
    // CLIP_YOUTUBE=1 بيشغّل استقبال لينكات يوتيوب/تيك توك عن طريق yt-dlp + بروكسي.
    // وهو مقفول افتراضيًا: مع القفل، اللينكات دي بترجع نفس رسالة الرفض القديمة،
    // ومفيش تحديث لبروكسيهات ولا تشغيل لـ yt-dlp. المفتاح ده هو الفرق الوحيد.
    'youtube'        => filter_var(getenv('CLIP_YOUTUBE') ?: '0', FILTER_VALIDATE_BOOLEAN),
    'ytdlp'          => getenv('CLIP_YTDLP') ?: 'yt-dlp',
    // أقصى 480p عشان الحجم والوقت على السيرفر المجاني، وآخر بديل بياخد أي حاجة
    // بدل ما يفشل: يوتيوب ساعات بيرد بقائمة صيغ مختصرة.
    'youtube_format' => 'bv*[height<=480]+ba/b[height<=480]/bv*+ba/b',
    // أقصى حجم للفيديو اللي بيتنزّل من يوتيوب (بيتحط لـ yt-dlp كـ --max-filesize)
    'youtube_max_bytes' => 60 * 1024 * 1024,

    // مخزن البروكسيهات: بيتجاب من قوائم عامة، وكل بروكسي بيتثبت إنه فعلاً
    // بيجيب لينك ستريم من يوتيوب قبل ما يدخل المخزن. الهدف 10–30 بروكسي.
    'proxy_sources' => [
        'https://raw.githubusercontent.com/TheSpeedX/PROXY-List/master/http.txt',
        'https://raw.githubusercontent.com/monosans/proxy-list/main/proxies/http.txt',
        'https://raw.githubusercontent.com/proxifly/free-proxy-list/main/proxies/protocols/http/data.txt',
        'https://api.proxyscrape.com/v4/free-proxy-list/get?request=display_proxies&protocol=http&proxy_format=ipport&format=text',
        'https://raw.githubusercontent.com/zloi-user/hideip.me/main/http.txt',
        'https://raw.githubusercontent.com/vakhov/fresh-proxy-list/master/http.txt',
        'https://raw.githubusercontent.com/roosterkid/openproxylist/main/HTTPS_RAW.txt',
        'https://raw.githubusercontent.com/proxy4parsing/proxy-list/main/http.txt',
        'https://raw.githubusercontent.com/mmpx12/proxy-list/master/http.txt',
    ],
    'proxy_pool_target'     => 20,   // عدد البروكسيهات الشغالة اللي بنحتفظ بيهم (10–30)
    'proxy_probe_limit'     => 200,  // أقصى عدد مرشحين بنفحصهم في التحديث الواحد
    'proxy_concurrency'     => 4,    // كام بروكسي بنجربهم في نفس الوقت
    'proxy_probe_concurrency' => 24, // كام بروكسي بنفحصهم بالتوازي في الفلتر السريع
    'proxy_reproof_count'     => 25,   // كام بروكسي شغال بنعيد إثباتهم في دفعة الصيانة
    'proxy_tries'           => 5,    // كام بروكسي بنجربهم للمهمة الواحدة
    'proxy_max_age_minutes' => 120,  // البروكسي اللي عدّى عليه ده من غير نجاح بيتشال
    'proxy_refresh_minutes' => 20,   // كل قد إيه العامل بيحدّث المخزن (15–30)
    'proxy_refresh_budget'  => 150,  // أقصى ثواني للتحديث الواحد (أداة يدوية)
    // الدفعات: العامل بيشتغل دفعة صغيرة كل شوية بدل عملية واحدة طويلة
    'proxy_slice_candidates' => 100,  // كام مرشح في الدفعة
    'proxy_slice_budget'     => 110,  // أقصى ثواني للدفعة
    'proxy_slice_minutes'    => 2,    // كل قد إيه دفعة (طول ما لسه محتاجين بروكسيهات)
    'proxy_list_hours'       => 6,    // نعيد جلب القوائم كل قد إيه
    'proxy_tcp_timeout'     => 5,    // مهلة فحص الوصول ليوتيوب
    'proxy_ytdlp_timeout'   => 30,   // مهلة تجربة yt-dlp على بروكسي واحد
    'proxy_probe_url'       => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ',

    // مساحة القرص: مش بنشغّل دفعة ولا تنزيل لو المساحة الحرة أقل من كده.
    // yt-dlp بيفك نفسه في مجلد مؤقت (85 ميجا للعملية)، والقرص على Render 2 جيجا بس.
    'youtube_min_free_bytes' => 600 * 1024 * 1024,
    // عمر أقصى للمجلد المؤقت قبل ما الكنّاس يمسحه (بالثواني)
    'yt_tmp_max_age'         => 600,

    // مهلة كل مرحلة بالثواني
    'timeouts' => [
        'probe'    => 30,
        'analyze'  => 600,
        'section'  => 300,
        'sticker'  => 300,
        'clip'     => 600,
        'square'   => 300,
        'voice'    => 180,
        'download' => 180,
        'youtube'  => 240,
    ],

    // عرض التوقيت
    'timezone' => 'Africa/Cairo',
];
