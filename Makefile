# Deploy: make publish REMOTE=<rclone remote>:<path to app directory>,
# or set REMOTE=... in the optional, ignored deploy.env
-include deploy.env

# Code style, PHPStan and PHPUnit.
.PHONY: test
test: vendor/autoload.php
	composer lint
	composer test

# Installs dependencies (and the public suffix list) on first use and
# whenever composer.lock changes.
vendor/autoload.php: composer.lock
	composer install
	touch $@

# Fails unless config/config.php exists and is valid.
.PHONY: config
config: vendor/autoload.php
	@php -r 'require "vendor/autoload.php"; try { HetznerDnsapiProxy\Config::load("config/config.php"); } catch (Throwable $$e) { fwrite(STDERR, $$e->getMessage() . "\n"); exit(1); }'

# Runtime files, config, public suffix list and production dependencies
# into build/.
.PHONY: build
build: config
	rm -rf build
	mkdir -p build/config build/data
	cp -r .htaccess public src composer.json composer.lock build/
	cp config/.htaccess config/config.php build/config/
	cp data/.htaccess data/public_suffix_list.dat build/data/
	cd build && composer install --no-dev --no-scripts --optimize-autoloader --no-interaction --quiet
	printf 'Require all denied\n' > build/vendor/.htaccess
	rm build/composer.json build/composer.lock

# Refuses to deploy when tests fail. Remote files missing in build/ are
# deleted, except the runtime state in data/ (log, rate limit files).
.PHONY: publish
publish: remote config test build
	rclone sync -v \
		--filter '+ /data/.htaccess' \
		--filter '+ /data/public_suffix_list.dat' \
		--filter '- /data/**' \
		build/ $(REMOTE)

.PHONY: remote
remote:
	@test -n "$(REMOTE)" || { echo "Set REMOTE, e.g. make publish REMOTE=mywebspace:dnsapi"; exit 1; }
