.PHONY: test test-renderer test-php test-browser test-integration

test: test-renderer test-php

test-renderer:
	cd renderer && npm test

test-php:
	docker run --rm \
		--entrypoint php \
		-v "$(CURDIR):/project:ro" \
		freshrss/freshrss:1.29.1 \
		/project/xExtension-MathRender/tests/run.php

test-browser:
	cd browser-tests && npm test

test-integration:
	./tests/integration/run.sh
