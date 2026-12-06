# The machine bin/test runs the suite on when no DISPATCH_TEST_HOST is set: PHP 8.3 with mysqli, Composer, git, curl,
# unzip, Python 3 and dash as /bin/sh (the installers' tests run them in a real POSIX shell).
FROM php:8.3-cli-bookworm
RUN apt-get update \
	&& apt-get install -y --no-install-recommends git unzip python3 \
	&& rm -rf /var/lib/apt/lists/* \
	&& docker-php-ext-install mysqli
COPY --from=composer:2.8 /usr/bin/composer /usr/local/bin/composer
# Not root: some tests check that a file only its owner can read stays unread, which root would read anyway. The
# folders the volumes mount on are made here, so the volumes start out owned by this user.
RUN useradd --create-home --uid 1000 tester \
	&& mkdir -p /home/tester/.cache/dispatch-tests /repo/vendor \
	&& chown -R tester:tester /home/tester /repo
USER tester
WORKDIR /repo
