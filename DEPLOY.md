# النشر على Hostinger (Cloud Startup)

خطة Cloud Startup تدعم PHP 8.3 وMySQL وSSH وComposer وCron، وهذا كل ما يحتاجه النظام.

## مرة واحدة

1. **hPanel ← Websites ← Manage ← Advanced ← PHP Configuration**: اختر PHP 8.3 وفعّل `intl`, `zip`, `gd`, `pdo_mysql`, `fileinfo`.
2. **Databases ← MySQL Databases**: أنشئ قاعدة بيانات ومستخدماً، واحفظ الاسم وكلمة المرور.
3. **Advanced ← SSH Access**: فعّل SSH ثم اتصل:

```bash
cd ~/domains/YOUR-DOMAIN
git clone https://github.com/molhamhosini/Balance-Business.git app
cd app
composer install --no-dev --optimize-autoloader --no-scripts   # Hostinger يعطّل proc_open
php artisan package:discover
cp .env.example .env
php artisan key:generate
nano .env   # APP_ENV=production, APP_DEBUG=false, APP_URL=https://YOUR-DOMAIN, DB_*, SEED_PASSWORD
php artisan migrate --seed --force
ln -s ../storage/app/public public/storage   # بدلاً من storage:link
php artisan filament:optimize && php artisan optimize
```

4. اجعل مجلد الموقع يشير إلى `public`:

```bash
cd ~/domains/YOUR-DOMAIN
mv public_html public_html_old
ln -s app/public public_html
```

5. **Advanced ← Cron Jobs**: أضف مهمة يومية الساعة 2:00 صباحاً للنسخ الاحتياطي. استخدم مسار PHP الذي يظهره الأمر `which php`
   (لأن `schedule:run` يحتاج `proc_open` المعطّل على Hostinger، نشغّل أمر النسخ مباشرة):

```
/opt/alt/php83/usr/bin/php /home/USER/domains/YOUR-DOMAIN/app/artisan backup:database
```

عند غياب `mysqldump` أو `proc_open` يأخذ النظام النسخة الاحتياطية ويسترجعها بـ PHP مباشرة.

6. سجّل الدخول على `https://YOUR-DOMAIN/admin` بحساب `admin@example.com` وغيّر كلمات المرور، ثم من
   **إعدادات الشركة** أدخل الاسم والرقم الضريبي والشعار لكل شركة، ومن **الفروع** تأكد من الإمارة.

## إرسال الفواتير بالإيميل

أنشئ بريدًا من **hPanel ← Emails** (مثل `invoices@YOUR-DOMAIN`) ثم أضف إلى `.env`:

```
MAIL_MAILER=smtp
MAIL_HOST=smtp.hostinger.com
MAIL_PORT=465
MAIL_SCHEME=smtps
MAIL_USERNAME=invoices@YOUR-DOMAIN
MAIL_PASSWORD="كلمة مرور البريد"
MAIL_FROM_ADDRESS=invoices@YOUR-DOMAIN
MAIL_FROM_NAME="اسم الشركة"
```

ثم `php artisan config:clear && php artisan optimize`. الإرسال عبر واتساب لا يحتاج أي إعداد: يفتح واتساب ويب أو التطبيق والرسالة جاهزة.

## التحديثات

> مهم: الأمر `php` وحده في SSH على Hostinger قد يشغّل PHP 8.2. استعمل المسار الكامل `/opt/alt/php83/usr/bin/php` بدلاً من `php`
> (مثلاً `/opt/alt/php83/usr/bin/php artisan migrate --force` و `/opt/alt/php83/usr/bin/php $(which composer) install ...`)،
> أو أضف مرة واحدة إلى `~/.bashrc` السطر `alias php=/opt/alt/php83/usr/bin/php` ثم افتح جلسة SSH جديدة.

```bash
cd ~/domains/YOUR-DOMAIN/app
php artisan down
git pull
composer install --no-dev --optimize-autoloader --no-scripts
php artisan package:discover
php artisan migrate --force
php artisan optimize
php artisan up
```

## النسخ الاحتياطي والاسترجاع

- تلقائياً كل يوم الساعة 2:00 صباحاً (توقيت الإمارات) إلى `storage/app/backups` مع الاحتفاظ بآخر 30 نسخة.
- يدوياً: `php artisan backup:database`
- استرجاع: `php artisan backup:restore storage/app/backups/FILE.sql.gz`
- من البرنامج: الإعدادات ← «النسخ الاحتياطي» (لمدير النظام فقط): إنشاء نسخة الآن، تنزيل، استرجاع (يأخذ نسخة من الوضع الحالي أولاً)، حذف.
- قبل كل استيراد بيانات تُؤخذ نسخة تلقائية (نوع «قبل الاستيراد»، يُحتفظ بآخر 20).
- الاسترجاع يعيد قاعدة البيانات كاملة (كل الشركات والمستخدمين) إلى وقت النسخة.
- يُنصح أيضاً بتفعيل النسخ الاحتياطي اليومي من Hostinger ونسخ المجلد خارج الخادم دورياً.
- معيار القبول يطلب تجربة استرجاع ناجحة مرة واحدة على الأقل: جرّبها على قاعدة بيانات تجريبية.

## الحماية (مطلوب مرة واحدة بعد تحديث الأمان)

بعد خطوات «التحديثات» أعلاه (فيها `composer install` لأن النظام أضاف مكتبة رمز QR للتحقق بخطوتين، و`migrate` لجدول سجل الدخول):

1. **ملف `.env` على الخادم** (`nano .env`) تأكد من هذه القيم بالضبط ثم `php artisan optimize`:

```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://YOUR-DOMAIN
LOG_LEVEL=warning
```

   - `APP_URL` يجب أن يبدأ بـ `https://`: عندها تُرسل كوكيز الجلسة عبر HTTPS فقط تلقائياً.
   - تشفير الجلسات صار مفعّلاً دائماً من الكود (لا يهم ما في `SESSION_ENCRYPT`). بعد التحديث سيُطلب من الجميع تسجيل الدخول مرة واحدة من جديد.
2. **احمِ ملف الإعدادات** من القراءة لغيرك: `chmod 600 .env`
3. **hPanel ← Security ← SSL**: تأكد أن الشهادة فعّالة، وفعّل **Force HTTPS** حتى يتحول كل دخول بـ `http://` إلى `https://`.
4. **جرّب** أن هذه الروابط ترفض (تظهر 403 أو 404، وليس محتوى الملف):
   `https://YOUR-DOMAIN/.env` و `https://YOUR-DOMAIN/.git/config`
5. **الحساب الافتراضي**: إذا كان `admin@example.com` ما زال موجوداً فغيّر بريده إلى بريدك الحقيقي وكلمة المرور إلى كلمة قوية (10 أحرف على الأقل، فيها حروف وأرقام).
6. **التحقق بخطوتين**: كل مستخدم يفعّله من قائمة المستخدم (أعلى الصفحة) ← «التحقق بخطوتين»، بتطبيق Google Authenticator أو Microsoft Authenticator. ابدأ بحسابات مدير النظام. احفظ رموز الاسترداد في مكان آمن. إذا فقد مستخدم هاتفه: الإعدادات ← المستخدمون ← «إعادة ضبط التحقق بخطوتين».
7. **حساب Hostinger نفسه**: فعّل التحقق بخطوتين على حساب hPanel (Account ← Security)، واستخدم كلمة مرور قوية لقاعدة البيانات وللـ SSH، وفعّل النسخ الاحتياطي اليومي من Hostinger.

### ماذا يحمي النظام الآن

- **تسجيل الدخول**: 5 محاولات في الدقيقة لكل IP، وإيقاف الحساب 15 دقيقة بعد 10 كلمات مرور خاطئة من أي مكان. كلمات المرور الجديدة 10 أحرف على الأقل مع حروف وأرقام.
- **التحقق بخطوتين** (اختياري لكل مستخدم): رمز من 6 أرقام يُستخدم مرة واحدة، و8 رموز استرداد مخزنة مشفّرة. بعد 5 رموز خاطئة يُخرج المستخدم ويعيد إدخال كلمة المرور.
- **سجل الدخول** (الإعدادات ← سجل الدخول): كل دخول وخروج ومحاولة فاشلة وإيقاف مع IP والمتصفح، مع فلتر «التحذيرات فقط».
- **الجلسات**: مشفرة في قاعدة البيانات، كوكيز HttpOnly وSecure وSameSite، وتغيير كلمة المرور يُخرج الجلسات الأخرى.
- **رؤوس أمان** على كل صفحة: منع عرض البرنامج داخل مواقع أخرى (Clickjacking)، منع تخمين نوع الملفات، HSTS، منع الفهرسة في محركات البحث.
- **الملفات المرفوعة**: الصورة لا تُعرض في المتصفح إلا إذا كانت صورة حقيقية (PNG/JPG/GIF/WEBP)، وغير ذلك يُنزّل فقط داخل «صندوق رمل». الشعار لا يقبل SVG. ملفات Excel المستوردة محددة النوع والحجم.
- **الصلاحيات بين الشركات**: مدير المستخدمين يمنح الوصول للشركات التي هو عضو فيها فقط، ولا يستطيع تعديل مستخدم يعمل في شركة لا يصل إليها.
- **النسخ الاحتياطية**: تنزيل النسخة أو استرجاعها أو حذفها يطلب كلمة مرور المدير مرة أخرى.
- **الخادم**: `.htaccess` يرفض الملفات المخفية (`.env`، `.git`) وملفات `sql/log/gz`، ووضع التصحيح لا يعمل أبداً على الخادم الحقيقي حتى لو تُرك `APP_DEBUG=true` بالخطأ.

## ملاحظات

- إذا رفض الخادم إنشاء الـ Triggers أثناء `migrate` فسيستمر التثبيت، ويبقى سجل التدقيق محمياً من داخل التطبيق.
- لا تضع `APP_DEBUG=true` على الخادم الحقيقي.
