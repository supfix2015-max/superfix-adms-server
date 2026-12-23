# تسليم البصمات عبر HTTP مع قراءة تأكيدية

مسار اختياري للأجهزة التي لا تدعم HTTPS ولا ترسل token. **معطّل افتراضيًا**، ولا يحتاج أي تغيير في قاعدة البيانات.
الكود: `app/Services/FingerprintHttpDelivery.php`

## مسار المهمة

1. قراءة الخانة من الجهاز `DATA QUERY FINGERTMP PIN/FID`. إذا كانت مشغولة بقالب آخر تتوقف المهمة بحالة `conflict` ولا يُكتب شيء.
2. إنشاء المستخدم `DATA UPDATE USERINFO` فقط إذا طُلب ذلك عند الاعتماد.
3. إرسال القالب `DATA UPDATE FINGERTMP` مرة واحدة.
4. قراءة الخانة مجددًا ومقارنة المحتوى.

الحالة `done` لا تُسجَّل إلا بعد تطابق القراءة الأخيرة. رد `Return=0` وحده لا يكفي.

## الإعدادات

| المتغير | المعنى |
| --- | --- |
| `ZKTECO_FINGERPRINT_HTTP_DELIVERY` | `true` للتشغيل. الافتراضي `false` |
| `ZKTECO_FINGERPRINT_HTTP_SERIALS` | أرقام تسلسلية محددة مفصولة بفواصل، دون wildcard |
| `ZKTECO_FINGERPRINT_HTTP_NOT_BEFORE` | وقت UTC بصيغة `YYYY-MM-DD HH:MM:SS`. الاعتمادات الأقدم منه لا تُرسل |
| `ZKTECO_FINGERPRINT_HTTP_IP_STABLE_MINUTES` | مدة ثبات عنوان المصدر قبل الإرسال. الافتراضي 10 |
| `ZKTECO_FINGERPRINT_HTTP_EMPTY_CODES` | أكواد «الخانة فارغة» لأجهزتكم، مثل `-1`. تُضبط بعد المعايرة فقط |

يعتمد فحص العنوان على `ZKTECO_REGISTRY_PROXIES` الحالي. إذا كان للجهاز عنوان ثابت فاستخدم `ZKTECO_FINGERPRINT_TRUSTED_SOURCES`.

## الأوامر

    php artisan adms:fp-http explain --serial=SERIAL
    php artisan adms:fp-http office-test --biometric=ID --pin=909093 --actor=ADMIN_ID --confirm
    php artisan adms:fp-http retry --job=ID --actor=ADMIN_ID --confirm

`explain` للقراءة فقط ويعرض سبب رفض آخر اتصال. `retry` يبدأ دائمًا بقراءة الخانة، والحد الأقصى 3 محاولات.

## حدود معروفة

* الرقم التسلسلي وعنوان IP ليسا مصادقة، وHTTP غير مشفّر: من يستطيع قراءة المسار الشبكي يستطيع قراءة القالب.
* التطابق يثبت أن الجهاز أعاد القالب نفسه. المطابقة الفعلية تحتاج إصبعًا حقيقيًا على الجهاز.
* إذا لم يدعم الجهاز استعلام الخانة، لا يُرسل إليه شيء.

## التراجع

اضبط `ZKTECO_FINGERPRINT_HTTP_DELIVERY=false` وأعد النشر. المهام غير المكتملة تبقى في السجل ولا يلتقطها المسار القديم.

## المحاكاة

    composer install
    php tests/HttpSimulator/baseline.php   # السلوك الحالي
    php tests/HttpSimulator/run.php        # المسار الجديد

تشغّل المحاكاة التطبيق نفسه على `127.0.0.1` ببيانات صناعية وSQLite مؤقتة. لا تحل محل اختبار على SQL Server أو جهاز حقيقي.
