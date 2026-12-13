PHP ?= php
NPM ?= npm
APP_NAME ?= restic_mount

.PHONY: lint test test-unit test-e2e frontend build appstore clean

lint:
	find appinfo lib tests -name '*.php' -print0 | xargs -0 -n1 $(PHP) -l

test: test-unit

test-unit:
	$(PHP) tests/unit/run.php

test-e2e:
	tests/e2e/run.sh

frontend:
	cd js && $(NPM) ci --no-audit --no-fund && $(NPM) run build

# Build the app store tarball (build/artifacts/appstore/restic_mount.tar.gz).
build: appstore

appstore: frontend
	rm -rf build/artifacts
	mkdir -p build/artifacts/appstore/staging/$(APP_NAME)
	tar -cf - \
		--exclude=./build \
		--exclude=./.git \
		--exclude=./.github \
		--exclude=./tests \
		--exclude=./node_modules \
		--exclude=./js/node_modules \
		--exclude=./js/src \
		--exclude=./js/package.json \
		--exclude=./js/package-lock.json \
		. | tar -xf - -C build/artifacts/appstore/staging/$(APP_NAME)
	tar -czf build/artifacts/appstore/$(APP_NAME).tar.gz \
		-C build/artifacts/appstore/staging $(APP_NAME)
	@echo "Created build/artifacts/appstore/$(APP_NAME).tar.gz"

clean:
	rm -rf build
