<?php
/**
 * Persian localization for native WXR discovery.
 *
 * @package WP_AI_Bridge
 */
return array(
	'WXR contains serialized PHP objects or references that are not safe to import.' => 'فایل WXR حاوی اشیای سریال سازی شده یا ارجاعات ناامن PHP است.',
	'Publishing imported WXR content requires Live Content authorization.' => 'برای انتشار نوشته های درون ریزی شده WXR دسترسی Live Content لازم است.',
	'Native import plan exceeds the configured MCP response budget.' => 'برنامه درون ریزی از اندازه مجاز پاسخ MCP فراتر رفته است.',
	'WXR is too large for the current PHP full-parser memory envelope; use a larger authorized WordPress worker.' => 'حجم WXR برای حافظه پردازشگر PHP موجود زیاد است؛ از محیط دارای حافظه بیشتر استفاده کنید.',
	'Official WordPress Importer could not safely parse the exact private WXR.' => 'درون ریز رسمی وردپرس نتوانست فایل خصوصی WXR را به درستی بخواند.',
	'Import requires the same registered content types as its native WXR source.' => 'انواع محتوای مورد نیاز WXR باید در وردپرس مقصد ثبت شده باشند.',
	'Import requires registered taxonomies from the verified WXR.' => 'رده بندی های موجود در WXR باید در وردپرس مقصد ثبت شده باشند.',
	'Private WXR bytes changed after the native preview.' => 'محتوای فایل WXR بعد از پیش نمایش تغییر کرده است.',
	'Native WXR import identity could not be bound.' => 'ثبت هویت عملیات درون ریزی WXR ممکن نیست.',
	'WXR import plan, current target or authorization changed; review a new plan before importing.' => 'برنامه، مقصد یا مجوز درون ریزی تغییر کرده است؛ ابتدا برنامه جدید را بررسی کنید.',
	'Native WXR posts already exist; a new explicit allow-existing plan is required.' => 'برخی نوشته های WXR از قبل موجودند؛ برای تغییر آنها برنامه و مجوز صریح لازم است.',
	'Native WordPress Importer was interrupted after a durable claim. Inspect WordPress content and transfer status; do not retry.' => 'درون ریزی وردپرس پس از ثبت قطعی عملیات متوقف شد؛ محتوای سایت و وضعیت انتقال را بررسی کنید و عملیات را تکرار نکنید.',
	'Enable and activate the official WordPress Importer with WP_LOAD_IMPORTERS configured before the WordPress request.' => 'افزونه رسمی WordPress Importer باید فعال باشد و WP_LOAD_IMPORTERS پیش از اجرای درخواست تنظیم شود.',
	'The active official WordPress Importer provider could not be verified.' => 'اعتبار افزونه فعال درون ریز رسمی وردپرس تأیید نشد.',
	'Use a reviewed compatible version of the official WordPress Importer before executing imports.' => 'برای درون ریزی از نسخه بازبینی شده و سازگار WordPress Importer استفاده کنید.',
	'Native WordPress import plus Site Configuration, Builder Write and administrator authority are required.' => 'دسترسی درون ریزی وردپرس، تنظیمات سایت، نگارش و اختیار مدیر الزامی است.',
	'Invalid private WXR plan or explicit native import parameters.' => 'پارامترهای برنامه یا اجرای خصوصی WXR معتبر نیستند.',
	'An authorized WordPress export principal and one native content type are required.' => 'کاربر دارای مجوز برون‌بری وردپرس و یک نوع محتوای معتبر لازم است.',
	'Private WXR producer cleanup requires administrator inspection.' => 'پاک‌سازی فایل موقت تولید خروجی WXR به بررسی مدیر نیاز دارد.',
	'An authorized verified WXR transfer is required to preview an import.' => 'برای پیش‌نمایش درون‌بری، انتقال WXR تأییدشده با مجوز معتبر لازم است.',
	'WXR summary exceeds the configured MCP response budget.' => 'خلاصه WXR از ظرفیت پاسخ MCP تنظیم‌شده فراتر رفته است.',
	'Site Configuration and native WordPress export permission are required.' => 'دسترسی تنظیمات سایت و مجوز اصلی برون‌بری وردپرس لازم است.',
	'Invalid WXR export discovery selector.'      => 'پارامترهای شناسایی خروجی WXR نامعتبر است.',
	'Native exportable WordPress content types are unavailable.' => 'نوع‌های محتوای قابل برون‌بری وردپرس در دسترس نیست.',
	'Exportable content types changed; restart discovery from offset zero.' => 'نوع‌های محتوای قابل برون‌بری تغییر کرده‌اند؛ شناسایی را از ابتدا تکرار کنید.',

	'Native export and Site Configuration authorization are required.' => 'برای خروجی WXR مجوز برون‌بری وردپرس و دسترسی تنظیمات سایت لازم است.',
	'Invalid WXR export type or staging budget.'  => 'نوع محتوای خروجی WXR یا سهمیه فضای موقت نامعتبر است.',
	'This WordPress post type is not exportable.' => 'این نوع محتوای وردپرس قابلیت برون‌بری ندارد.',
	'WXR export must begin before HTTP headers have been sent.' => 'برون‌بری WXR باید پیش از ارسال سرآیندهای HTTP آغاز شود.',
	'Native WXR export could not complete within the available private staging budget.' => 'برون‌بری WXR در محدودیت فضای خصوصی تخصیص‌یافته کامل نشد.',
	'Native WXR export must use a new WordPress request for every attempt.' => 'برای هر بار برون‌بری WXR باید یک درخواست جدید وردپرس ارسال شود.',

	'Native WordPress import and Site Configuration authorization are required.' => 'برای بررسی WXR مجوز درون‌بری وردپرس و دسترسی تنظیمات سایت لازم است.',
	'Invalid private WXR preview parameters.' => 'پارامترهای بررسی WXR خصوصی نامعتبر هستند.',
	'The WXR artifact belongs to another WordPress blog.' => 'فایل WXR به سایت وردپرسی دیگری تعلق دارد.',
	'WXR preview requires an owner-only internal temporary artifact.' => 'بررسی WXR نیازمند فایل موقت داخلی با دسترسی محدود به مالک است.',
	'WXR preview exceeds the available byte budget or source length changed.' => 'حجم WXR از سهمیه موجود فراتر رفته یا اندازه فایل تغییر کرده است.',
	'WXR source SHA-256 changed after staging.' => 'اثر انگشت SHA-256 فایل WXR پس از ذخیره‌سازی موقت تغییر کرده است.',
	'Streaming XMLReader is unavailable for WXR inspection.' => 'ابزار XMLReader برای بررسی جریانی WXR در دسترس نیست.',
	'The WXR artifact did not pass bounded structural XML inspection.' => 'فایل WXR بررسی ساختاری XML با محدودیت منابع را با موفقیت نگذرانده است.',
	'The WXR document is incomplete or has an unsupported version.' => 'سند WXR ناقص است یا نسخه پشتیبانی‌نشده دارد.',
	'Invalid native WXR analysis resource budgets.' => 'سهمیه\u200cهای منابع برای تحلیل WXR با ابزار رسمی وردپرس نامعتبر است.',
	'WXR file exceeds the full-parser input byte budget; structural inspection remains available.' => 'حجم WXR از سهمیه ورودی تحلیلگر رسمی بیشتر است؛ بررسی ساختاری همچنان ممکن است.',
	'The official WordPress Importer is not enabled for this request.' => 'افزونه رسمی درون\u200cبری وردپرس برای این درخواست فعال نیست.',
	'Official WordPress Importer could not consistently parse the staged WXR.' => 'درون\u200cبر رسمی وردپرس نتوانست فایل موقت WXR را به\u200cصورت سازگار تحلیل کند.',
);
