FROM freshrss/freshrss:1.29.1

COPY --chown=www-data:www-data xExtension-MathRender /var/www/FreshRSS/extensions/xExtension-MathRender
COPY tests/integration /math-render-test

