# مزامنة كل الأجهزة

الصفحة: `Fingerprints → Sync All Devices` على at2 (`/admin/biometrics/sync`). لا تحتاج أي جدول أو سكربت SQL جديد.

1. **Read all devices** يطلب من كل جهاز كل بصماته.
2. **Save new in the database** يحفظ ما وصل ولم يكن محفوظًا. لا يستبدل أي نسخة محفوظة، ولا يقبل إلا ما وصل من عنوان أعاد بصمة معروفة لهذا الجهاز.
3. **Approve all** يعتمد كل النواقص لكل الأجهزة، أو **Send all** لجهاز واحد (جهاز جديد)، أو كل اسم مع كل جهاز من القائمة.
4. **Send from the database** يختار موظفين وأجهزة ويرسل ما هو محفوظ في `adms.employee_biometrics`. الجدول القديم `dbo.EmployeeTemplate` غير مستخدم.

"Missing" خطة وليست إثباتًا: كل نسخة معتمدة تمر عبر `FingerprintHttpDelivery` الذي يسأل الجهاز نفسه قبل الكتابة ويقرأ البصمة بعدها.
الأسماء المتعارضة والأرقام المستثناة والبصمات المختلفة لنفس الإصبع لا تدخل في "الموافقة على الكل" وتظهر تحت On hold مع السبب.

## جهاز جديد

1. يُضاف في `dbo.Device` ويُعتمد في Device Management مع صلاحيات البصمات والاستقبال.
2. يُضاف رقمه إلى `ZKTECO_FINGERPRINT_HTTP_SERIALS` ويُعاد النشر.
3. تُسجَّل عليه بصمة واحدة برقم تجريبي غير مستخدم. من دونها لا يستطيع السيرفر التعرف على الجهاز فلا يرسل له شيئًا.
4. **Send all**.

المطلوب من الإعدادات: `ZKTECO_FINGERPRINT_HTTP_MODE=deliver` و`..._PROOF=direct` و`..._NOT_BEFORE`، وللقراءة `ZKTECO_FINGERPRINT_REVIEW_DISPATCH` و`..._REVIEW_SERIAL_ONLY`.

**Stop** يسحب ما لم يبدأ بعد. الإصبع الذي بدأ يكتمل.

الاختبار: `php tests/HttpSimulator/sync.php`
