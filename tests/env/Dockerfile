# The machine bin/test runs the suite on when no DISPATCH_TEST_HOST is set: PHP 8.3 with mysqli, GD and exif (record
# photos are made smaller and given thumbnails, DSP-251), Composer, git, curl, unzip, Python 3 and dash as /bin/sh
# (the installers' tests run them in a real POSIX shell).
FROM php:8.3-cli-bookworm
RUN apt-get update \
	&& apt-get install -y --no-install-recommends git unzip python3 libpng-dev libjpeg62-turbo-dev libwebp-dev \
	&& rm -rf /var/lib/apt/lists/* \
	&& docker-php-ext-configure gd --with-jpeg --with-webp \
	&& docker-php-ext-install mysqli gd exif
COPY --from=composer:2.8 /usr/bin/composer /usr/local/bin/composer
# Not root: some tests check that a file only its owner can read stays unread, which root would read anyway. The
# folders the volumes mount on are made here, so the volumes start out owned by this user.
RUN useradd --create-home --uid 1000 tester \
	&& mkdir -p /home/tester/.cache/dispatch-tests /repo/vendor \
	&& chown -R tester:tester /home/tester /repo
USER tester
WORKDIR /repo
