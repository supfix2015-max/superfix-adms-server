# تسليم البصمات عبر HTTP

مسار اختياري للأجهزة التي لا تدعم HTTPS ولا ترسل token. **معطّل افتراضيًا**، ولا يحتاج أي تغيير في قاعدة البيانات.

| الملف في `app/Services` | الدور |
| --- | --- |
| `FingerprintHttpChannel.php` | من يُسمح له، وترقيم الأوامر لكل مهمة ومحاولة ومرحلة |
| `TerminalRoster.php` | إثبات وجود رقم على الجهاز أو غيابه |
| `FingerprintHttpProbe.php` | فحص القراءة. لا يحتوي أي أمر كتابة |
| `FingerprintHttpDelivery.php` | التسليم |

## القواعد

1. غياب الرد ليس دليلًا على شيء. ينتهي بحالة `failed` أو `unknown`، ولا ينتهي بكتابة.
2. غياب المستخدم يثبت فقط إذا أبلغ الجهاز عن N مستخدم قبل القراءة وبعدها، ووصل N رقمًا مختلفًا بالضبط.
3. `USERINFO` يُرسل فقط لرقم ثبت غيابه. المستخدم الموجود لا يُرسل له أي أمر حساب، فلا يتغير اسمه أو صلاحيته.
4. خانة مستخدم موجود تحتاج قراءة كاملة للبصمات يطلبها المشغّل، ويجب أن يطابق عددها العدد الذي يبلغ عنه الجهاز.
5. يُعاد التحقق من الأعداد وعنوان المصدر في الاتصال نفسه الذي يحمل أمر الكتابة.
6. الحالة `done` تعني أن الجهاز أعاد القالب نفسه، وليس مجرد `Return=0`.

## الإعدادات

| المتغير | المعنى |
| --- | --- |
| `ZKTECO_FINGERPRINT_HTTP_MODE` | `off` (الافتراضي) أو `probe` للقراءة فقط أو `deliver` |
| `ZKTECO_FINGERPRINT_HTTP_SERIALS` | أرقام تسلسلية محددة مفصولة بفواصل، دون wildcard |
| `ZKTECO_FINGERPRINT_HTTP_NOT_BEFORE` | وقت UTC بصيغة `YYYY-MM-DD HH:MM:SS`. الاعتمادات الأقدم منه لا تُرسل |
| `ZKTECO_FINGERPRINT_HTTP_IP_STABLE_MINUTES` | مدة ثبات عنوان المصدر. الافتراضي 10 |

## الأوامر

    php artisan adms:fp-http explain --serial=SERIAL
    php artisan adms:fp-http probe --biometric=ID --actor=ADMIN_ID --confirm
    php artisan adms:fp-http office-test --biometric=ID --pin=909093 --actor=ADMIN_ID --confirm
    php artisan adms:fp-http retry --job=ID --actor=ADMIN_ID --confirm

التسليم مقفل لكل جهاز حتى ينجح فحص القراءة عليه. النتيجة صالحة 30 يومًا، وتُلغى إذا تغيّر إصدار البرنامج الثابت.

## حدود معروفة

* الرقم التسلسلي والعنوان وقائمة المستخدمين ليست مصادقة، وHTTP غير مشفّر.
* الجهاز الذي لا يرسل الحقل `INFO` مع أعداده لا يمكن التسليم إليه.
* القراءة الكاملة للبصمات تنقل كل قوالب الجهاز عبر HTTP، لذلك لا تبدأ تلقائيًا أبدًا.
* لا يكشف العدّ إضافة مستخدم وحذف آخر معًا بين الإثبات والكتابة. نافذة ذلك 10 دقائق كحد أقصى.
* المطابقة الفعلية تحتاج إصبعًا حقيقيًا على الجهاز.

## التراجع

اضبط `ZKTECO_FINGERPRINT_HTTP_MODE=off` وأعد النشر. المهام غير المكتملة تبقى في السجل ولا يلتقطها المسار القديم.

## الاختبارات

    composer install
    php tests/HttpSimulator/baseline.php
    ADMS_SIM_TSQL=/tmp/tsql.log php tests/HttpSimulator/run.php
    php tests/HttpSimulator/fuzz.php 250 11
    pip install sqlglot && python3 tests/HttpSimulator/check-tsql.py /tmp/tsql.log

تشغّل المحاكاة التطبيق نفسه على `127.0.0.1` ببيانات صناعية. محرك Laravel الخاص بـSQL Server يكتب الأوامر، ثم تُترجم لتعمل على SQLite. لا تحل محل جهاز حقيقي.

### على SQL Server حقيقي

تعمل السيناريوهات نفسها على SQL Server مؤقت على الجهاز نفسه، بمخطط قاعدة مبني من migrations وسكربتات هذا المستودع، وبحساب `adms_v2_app` المحدود. جداول `dbo` تقريبية لأن تعريفها غير موجود هنا.

    export ADMS_SIM_SQLSRV=127.0.0.1,14333 ADMS_SIM_SQLSRV_SA_PASSWORD_FILE=/path/to/file
    export ADMS_SIM_SQLSRV_CONTAINER=<اسم الحاوية>   # لاختبار إعادة تشغيل السيرفر
    php tests/HttpSimulator/run.php
    php tests/HttpSimulator/concurrency.php          # التزامن والأقفال والمعاملات وانقطاع الاتصال
    ADMS_SIM_RCSI=1 php tests/HttpSimulator/concurrency.php

ترفض الأداة أي عنوان غير الجهاز المحلي، وأي قاعدة `Att2000_V4` لم تنشئها هي. لا تشغّلها على سيرفر الإنتاج.
