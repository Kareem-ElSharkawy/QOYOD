# تكامل قيود (Qoyod) مع سمات

آخر تحديث: 23 فبراير 2026 | الإصدار 1.0

---

## نظرة عامة

تكامل سمات مع نظام قيود المحاسبي عبر Qoyod API v2.0. يعمل بنفس منطق Odoo: نظام Multi-ERP يختار النظام النشط من `erp_integrations` ويستدعي الكلاس المناسب تلقائياً.

**ما يدعمه التكامل:**
- مزامنة عملاء (إنشاء Customer في قيود)
- إرسال فواتير (إنشاء Invoice في قيود)
- إلغاء فاتورة (حذف Invoice)
- اختبار اتصال
- بحث عملاء وجلب فاتورة بالمعرف

**ما لا يدعمه (حالياً):**
- مزامنة عقارات / وحدات / عقود / أقساط (قيود لا يوفر هذه الـ endpoints)

---

## المتطلبات

- PHP 7.4+, cURL, JSON
- حساب في قيود مع API Key (يُولَّد من General Settings)
- Base URL: عادة `https://api.qoyod.com`

---

## الإعداد

### 1. إدراج سجل في erp_integrations

```sql
INSERT INTO `erp_integrations` (
  `erp_integration_title`, `provider`, `erp_integration_code`,
  `erp_api_url`, `api_secret`, `active`, `dt_created`, `dt_updated`
) VALUES (
  'ربط قيود', 'qoyod', 'qoyod',
  'https://api.qoyod.com', 'YOUR_QOYOD_API_KEY',
  1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
);
```

- `active = 1` لجعل قيود النظام النشط (يجب أن يكون سجل Odoo `active = 0` إن لم تُرد الاثنين معاً).
- `api_secret` = الـ API Key من إعدادات قيود.
- `erp_api_url` = عنوان الـ API (`https://api.qoyod.com`).

### 2. منتج ومخزن افتراضي (اختياري)

قيود يلزم كل فاتورة `inventory_id` وكل بند `product_id`. إن أردت تحديدهما من قاعدة البيانات:

```sql
ALTER TABLE `erp_integrations`
  ADD COLUMN `default_inventory_id` INT(11) NULL DEFAULT 1,
  ADD COLUMN `default_product_id` INT(11) NULL DEFAULT 1;
```

ثم حدّث سجل قيود:
```sql
UPDATE `erp_integrations`
SET `default_inventory_id` = 1, `default_product_id` = 1
WHERE `provider` = 'qoyod';
```

إن لم تُنفَّذ الـ ALTER يُستخدم 1 كقيمة افتراضية.

---

## التحقق من الملفات المطلوبة

تأكد من وجود الملفات التالية:

```
your-project/
├── functions_lib/
│   ├── qoyod.php                          ← دوال التكامل (qoyod_check, qoyod_request, qoyod_sync_client, qoyod_post)  [جديد]
│   ├── ERP_Qoyod.php                      ← كلاس Qoyod لنظام Multi-ERP (ينفذ ERP_Interface)  [جديد]
│   ├── odoo.php                           ← تكامل Odoo (موجود مسبقاً)
│   ├── erp.php                            ← دوال ERP الموحدة (erp_log, erp_save_log) (موجود مسبقاً)
│   ├── ERP_Odoo.php                       ← كلاس Odoo لنظام Multi-ERP (موجود مسبقاً)
│   ├── acc.php                            ← يحتوي على einv_return (موجود مسبقاً)
│   └── lib/erp/
│       └── src/
│           ├── Factory/
│           │   └── ERP_Factory.php         ← إضافة qoyod في SYSTEMS + default IDs في loadConfig  [معدل]
│           ├── Interface/
│           │   └── ERP_Interface.php       ← الواجهة الموحدة (موجود مسبقاً)
│           └── Functions/
│               └── ERP_Functions.php       ← الدوال المساعدة (موجود مسبقاً)
├── plt_einv.php                           ← صفحة الفواتير + إجراء erp_post_invoice (موجود مسبقاً)
└── QOYOD_INTEGRATION.md                   ← هذا الملف
```

### ملخص التغييرات

| الملف | النوع | الدور |
|-------|-------|------|
| `functions_lib/qoyod.php` | **جديد** | دوال التكامل: `qoyod_check`, `qoyod_request`, `qoyod_sync_client`, `qoyod_post` |
| `functions_lib/ERP_Qoyod.php` | **جديد** | كلاس `ERP_Qoyod` ينفذ `ERP_Interface` |
| `functions_lib/lib/erp/src/Factory/ERP_Factory.php` | **معدل** | إضافة `qoyod` في `SYSTEMS` ودعم `default_inventory_id` / `default_product_id` في `loadConfig` |

---

## الدوال (qoyod.php)

### qoyod_check()
جلب الإعداد من `erp_integrations` حيث `provider='qoyod'` و `active='1'`. يُرجع URL وAPI Key.

### qoyod_request($path, $method, $body)
طلب HTTP لـ Qoyod API. يرسل header `API-KEY` مع كل طلب.
```php
$res = qoyod_request('2.0/accounts', 'GET');
$res = qoyod_request('2.0/customers', 'POST', ['contact' => [...]]);
```

### qoyod_sync_client($client_id)
مزامنة عميل من `res_client` مع قيود:
- إن وُجد `erp_id` يُرجع نجاح (موجود مسبقاً).
- إن لم يوجد: POST `/2.0/customers` ثم حفظ `contact.id` في `res_client.erp_id`.

تعيين الحقول:

| Simaat (res_client) | Qoyod (contact) |
|---------------------|-----------------|
| entity_name | name |
| companyname / entity_name_en | organization |
| contact_email | email |
| contact_mobile | phone_number |
| vat_number | tax_number |
| — | status = "Active" |

### qoyod_post($einv_id, $table, $table_line)
إرسال فاتورة من `plt_einv`/`scm_einv` إلى قيود:
1. التحقق من الفاتورة و`erp_id` (إن كانت مرسلة مسبقاً يُرجع نجاح).
2. جلب/إنشاء عميل ومزامنته مع قيود.
3. جلب البنود من `plt_einv_line`/`scm_einv_line`.
4. بناء `line_items` بـ `product_id` افتراضي + qty, unit_price, description, tax_percent.
5. POST `/2.0/invoices` مع `contact_id`, `inventory_id`, `reference`, `issue_date`, `due_date`, `status`, `line_items`.
6. حفظ `invoice.id` في `erp_id` وتحديث `acl_status_code` (55630 / 55640).

تعيين الحقول:

| Simaat (plt_einv + lines) | Qoyod (invoice) |
|---------------------------|-----------------|
| res_client.erp_id | contact_id |
| einv_number | reference |
| einv_date (تحويل yyyy-mm-dd) | issue_date, due_date |
| — | inventory_id (من الإعداد) |
| — | status = "Approved" |
| بنود: qty, amt_st, desc_ar, pct_tax | line_items مع product_id افتراضي |

---

## كلاس ERP_Qoyod

ينفذ `ERP_Interface` (مثل `ERP_Odoo`):

| الدالة | التنفيذ |
|--------|---------|
| testConnection | GET `/2.0/accounts` |
| syncClient | qoyod_sync_client() |
| postInvoice | qoyod_post() |
| cancelInvoice | DELETE `/2.0/invoices/{id}` + مسح erp_id |
| getInvoice | GET `/2.0/invoices/{id}` |
| getClient | GET `/2.0/customers/{id}` |
| searchClient | GET `/2.0/customers?q[name_cont]=...` |
| syncProperty / syncUnit / syncContract / syncInstallment | ترجع "Not supported" |

---

## ERP_Factory — التعديل

سطر واحد أُضيف في `SYSTEMS`:
```php
'qoyod' => ['name' => 'Qoyod', 'name_ar' => 'قيود', 'class' => 'ERP_Qoyod', 'file' => 'ERP_Qoyod.php'],
```

و في `loadConfig()` أُضيف:
```php
'default_inventory_id' => isset($integration['default_inventory_id']) ? (int)$integration['default_inventory_id'] : 1,
'default_product_id'   => isset($integration['default_product_id'])   ? (int)$integration['default_product_id']   : 1,
```

---

## الاستخدام

بعد الإعداد يعمل كل شيء تلقائياً عبر الدوال الموحدة:

```php
// مزامنة عميل
$result = erp_sync_client(80);

// إرسال فاتورة
$result = erp_post_invoice(1062, 'plt_einv');

// اختبار اتصال
$result = ERP_Factory::testSystem('qoyod');
```

لا حاجة لاستدعاء `qoyod_*` مباشرة؛ الـ Factory يختار الكلاس حسب النظام النشط.

---

## السجلات

كل العمليات تُسجَّل في `erp_integ_log` بـ `provider = 'qoyod'`:
```sql
SELECT * FROM erp_integ_log WHERE provider = 'qoyod' ORDER BY dt_created DESC LIMIT 50;
```

---

## اختبار سريع

```php
// 1. اختبار الاتصال
$res = qoyod_request('2.0/accounts', 'GET');
print_r($res);

// 2. مزامنة عميل
$res = qoyod_sync_client(80);
print_r($res);

// 3. إرسال فاتورة
$res = erp_post_invoice(1062, 'plt_einv');
print_r($res);
```

---

## Qoyod API — ملخص الـ Endpoints المستخدمة

| Endpoint | Method | الاستخدام |
|----------|--------|-----------|
| `/2.0/accounts` | GET | اختبار الاتصال |
| `/2.0/customers` | GET | قائمة العملاء / بحث |
| `/2.0/customers/{id}` | GET | جلب عميل |
| `/2.0/customers` | POST | إنشاء عميل |
| `/2.0/invoices` | POST | إنشاء فاتورة |
| `/2.0/invoices/{id}` | GET | جلب فاتورة |
| `/2.0/invoices/{id}` | DELETE | حذف/إلغاء فاتورة |

المصادقة: Header `API-KEY: <your-key>` في كل الطلبات.
