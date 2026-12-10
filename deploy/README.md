# Clyx API

نفس تنسيق النشر في `D:\project\DEPLOY.md`.

- النوع: laravel
- الأسرار: `DEPLOY_HOST` `DEPLOY_USER` `DEPLOY_SSH_KEY` `DEPLOY_PATH` `APP_URL`
- `DEPLOY_SSH_PORT` اختياري، والافتراضي 22
- لتطبيق Node أضف `APP_SERVICE` باسم وحدة systemd
- ملف `.env` يبقى على الخادم ولا يرفع مع الكود
