# MediaWiki version
# Core tracks the head of MEDIAWIKI_BRANCH; set MEDIAWIKI_COMMIT_HASH to freeze it.
ARG MEDIAWIKI_BRANCH='REL1_47'
ARG MEDIAWIKI_COMMIT_HASH=''

# Base stage
# Named stages rather than inline COPY --from images: Dependabot only reads FROM.
FROM composer:2.11.4@sha256:872f2298b722b665f5f3e6d8589d77fdc37f509da946e6835e59d08b86d0f9d6 AS composer
FROM ghcr.io/mlocati/install-php-extensions:0.12.1@sha256:79562e25a7ee275cbd6f9f6e67ac7402a922613d62eeb042fddfb8bef40a1646 AS php-extension-installer

FROM php:8.5.14-fpm@sha256:35085904729fc0bf800edc2269e1db176ce268eb4eb22e5c7b49795fbcc6bd0c AS base

ARG UPDATE_PHP_EXTENSIONS=false

# PHP extensions
# install-php-extensions is used for simplicity since it also supports pecl and it can install wikidiff2 correctly
COPY --from=php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN --mount=type=cache,target=/tmp/phpexts-cache \
	set -eux; \
	echo "Updating PHP extensions: ${UPDATE_PHP_EXTENSIONS}"; \
	\
	if [ "${UPDATE_PHP_EXTENSIONS}" != "false" ]; then \
		echo "Clearing PHP extensions cache..."; \
		rm -rf /tmp/phpexts-cache/*; \
	fi; \
	\
	install-php-extensions \
		calendar \
		exif \
		intl \
		mysqli \
		zip \
		apcu \
		luasandbox \
		redis \
		# The installer's default wikidiff2 is behind the latest release
		wikidiff2:1.14.3 \
	;

# MediaWiki commit
# The clone below is cached like any other step, so on its own it keeps its
# first checkout until something else changes the layer. This stage runs on
# every build (bake passes a new MEDIAWIKI_HEAD_CHECK each time) and writes
# the commit to build. The source stage copies that file in before cloning,
# and COPY is cached by content, so the clone reruns only when it changes.
FROM composer AS mediawiki-head
ARG MEDIAWIKI_BRANCH
ARG MEDIAWIKI_COMMIT_HASH
ARG MEDIAWIKI_HEAD_CHECK
RUN set -eu; \
	commit="${MEDIAWIKI_COMMIT_HASH}"; \
	if [ -z "$commit" ]; then \
		commit=$(git ls-remote --exit-code https://github.com/wikimedia/mediawiki.git "refs/heads/${MEDIAWIKI_BRANCH}" | cut -f1); \
	fi; \
	[ -n "$commit" ]; \
	echo "MediaWiki ${MEDIAWIKI_BRANCH}: ${commit}"; \
	echo "$commit" > /mediawiki-commit

# MediaWiki source
# Cloned in its own stage so it runs in parallel with the PHP extension build
# in the base stage; it only needs git, which the composer image already ships.
FROM composer AS source

ARG MEDIAWIKI_BRANCH
ARG MEDIAWIKI_COMMIT_HASH
COPY --from=mediawiki-head /mediawiki-commit /tmp/mediawiki-commit

# Core's submodules (bundled extensions, skins, vendor) point at Gerrit, which
# rate-limits CI runners with HTTP 429 partway through the ~40 fetches. Fetch
# them from Wikimedia's GitHub mirrors instead, which carry the same commits.
# VisualEditor's nested lib/ve submodule lives outside /r/mediawiki/, so it
# needs its own rewrite.
RUN set -eux; \
	git config --global url.https://github.com/wikimedia/VisualEditor.git.insteadOf https://gerrit.wikimedia.org/r/VisualEditor/VisualEditor.git; \
	git config --global url.https://github.com/wikimedia/mediawiki-extensions-.insteadOf https://gerrit.wikimedia.org/r/mediawiki/extensions/; \
	git config --global url.https://github.com/wikimedia/mediawiki-skins-.insteadOf https://gerrit.wikimedia.org/r/mediawiki/skins/; \
	git config --global url.https://github.com/wikimedia/mediawiki-.insteadOf https://gerrit.wikimedia.org/r/mediawiki/; \
	git clone --single-branch --branch ${MEDIAWIKI_BRANCH} --depth 1 https://github.com/wikimedia/mediawiki.git /var/www/mediawiki; \
	cd /var/www/mediawiki; \
	if [ -n "${MEDIAWIKI_COMMIT_HASH}" ]; then \
		echo "Checking out commit: ${MEDIAWIKI_COMMIT_HASH}"; \
		git fetch --depth 1 origin ${MEDIAWIKI_COMMIT_HASH}; \
		git checkout ${MEDIAWIKI_COMMIT_HASH}; \
	fi; \
	git submodule update --init --recursive --depth 1 --jobs 8

# Builder stage
FROM base AS builder

# Build arguments
ARG UPDATE_SYSTEM_DEPENDENCIES=false
ARG UPDATE_COMPOSER_DEPENDENCIES=false

# System dependencies
RUN --mount=type=cache,target=/var/cache/apt,sharing=locked \
	--mount=type=cache,target=/var/lib/apt,sharing=locked \
	set -eux; \
	echo "Updating system dependencies: ${UPDATE_SYSTEM_DEPENDENCIES}"; \
	\
	if [ "${UPDATE_SYSTEM_DEPENDENCIES}" != "false" ]; then \
		echo "Clearing apt cache..."; \
		rm -rf /var/cache/apt/*; \
		rm -rf /var/lib/apt/lists/*; \
	fi; \
	\
	apt-get update; \
	apt-get install -y --no-install-recommends \
		git \
		unzip \
		openssh-client \
		# Applies patches/
		patch \
		# Required to build Pygments
		python3 \
		python3-venv \
	;

# Pygments
# Required for Extension:SyntaxHighlight
# This is compiled from source because both the bundled and Debian packages are too old
RUN --mount=type=cache,target=/root/.cache/pip \
	set -eux; \
	python3 -m venv /opt/venv; \
	/opt/venv/bin/pip install Pygments

# MediaWiki
# Ownership is set on copy rather than by a separate chown -R pass, which
# has to walk all ~77k files and adds up to a minute per stage.
RUN install -d -o www-data -g www-data /var/www/mediawiki /var/www/.composer
COPY --from=source --chown=www-data:www-data /var/www/mediawiki /var/www/mediawiki

COPY --from=composer /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/mediawiki

# Skins and extensions
# Defined in composer.local.json
COPY --chown=www-data:www-data ./composer.json /var/www/mediawiki/composer.local.json

USER www-data

RUN --mount=type=cache,target=/var/www/.composer/cache,uid=33,gid=33 \
	set -eux; \
	echo "Forcing composer update: ${UPDATE_COMPOSER_DEPENDENCIES}"; \
	\
	if [ "${UPDATE_COMPOSER_DEPENDENCIES}" != "false" ]; then \
		echo "Clearing composer cache..."; \
		rm -rf /var/www/.composer/cache/*; \
	fi; \
	\
	/usr/bin/composer config --no-plugins allow-plugins.composer/installers true; \
	\
	# Ignore security advisories
	/usr/bin/composer config --json audit.ignore '{"PKSA-y2cr-5h3j-g3ys": "ignored"}'; \
	\
	# Install from source (git clones) so Special:Version can show commit info,
	# except aws-sdk-php: nothing reads its git metadata and its full history is
	# over 600 MB, more than all the extensions and skins combined.
	/usr/bin/composer config --no-plugins preferred-install.aws/aws-sdk-php dist; \
	/usr/bin/composer config --no-plugins "preferred-install.*" source; \
	\
	# Install the skins and extensions
	/usr/bin/composer install --no-dev \
		--ignore-platform-reqs \
		--no-ansi \
		--no-interaction \
		--no-scripts; \
	\
	# Remove composer.lock so the next command won't use it
	rm -f composer.lock; \
	\
	# Needed so that composer would install the depedencies of the skins and extensions that we just installed
	/usr/bin/composer update --no-dev \
		--no-ansi \
		--no-interaction \
		--no-scripts;

# Our changes to core and extensions, one per file in patches/ (see the
# README). They run after Composer so extensions are in place. --fuzz=0 and
# --forward fail the build when a patch stops applying exactly, whether the
# code around it changed or upstream now has the same change, so a stale
# patch cannot linger. Bind-mounted, not copied, so the .patch files stay out
# of the image.
RUN --mount=type=bind,source=patches,target=/tmp/patches \
	set -eux; \
	for p in /tmp/patches/*.patch; do \
		[ -e "$p" ] || continue; \
		patch -p1 --forward --fuzz=0 --no-backup-if-mismatch --batch < "$p"; \
		sed -n 's#^+++ b/##p' "$p" | xargs -r -n1 php -l; \
	done

# Special:Version and the siteinfo API get commit info from GitInfo, which
# reads a gitinfo.json in each repo when $wgGitInfoCacheDirectory has none.
# Write those, then drop every .git: they are over three quarters of the
# compressed tree, and every node pulls the tree on each deploy. Tests go too.
RUN set -eu; \
	for d in . extensions/* skins/*; do \
		[ -e "$d/.git" ] || continue; \
		sha=$(git -C "$d" rev-parse HEAD); \
		head=$(git -C "$d" symbolic-ref -q HEAD || echo "$sha"); \
		url=$(git -C "$d" config --get remote.origin.url \
			|| git -C "$d" config --get-regexp '^remote\..*\.url$' | head -n1 | cut -d' ' -f2 \
			|| true); \
		php -r '[, $head, $sha, $date, $url] = $argv; \
			echo json_encode(["head" => $head, "headSHA1" => $sha, "headCommitDate" => (int)$date, \
				"branch" => preg_replace("#^refs/heads/#", "", $head), "remoteURL" => $url === "" ? false : $url]);' \
			-- "$head" "$sha" "$(git -C "$d" show -s --format=%ct HEAD)" "$url" > "$d/gitinfo.json"; \
	done; \
	find . -name .git -prune -exec rm -rf {} +; \
	rm -rf tests extensions/*/tests skins/*/tests

# Final image
FROM base AS final

ARG UPDATE_SYSTEM_DEPENDENCIES=false

# Runtime dependencies
RUN --mount=type=cache,target=/var/cache/apt,sharing=locked \
	--mount=type=cache,target=/var/lib/apt,sharing=locked \
	set -eux; \
	echo "Updating system dependencies: ${UPDATE_SYSTEM_DEPENDENCIES}"; \
	\
	if [ "${UPDATE_SYSTEM_DEPENDENCIES}" != "false" ]; then \
		echo "Clearing apt cache..."; \
		rm -rf /var/cache/apt/*; \
		rm -rf /var/lib/apt/lists/*; \
	fi; \
	\
	apt-get update; \
	apt-get install -y --no-install-recommends \
		# Sysops tools
		openssh-client \
		nano \
		rsync \
		s3cmd \
		unzip \
		# MediaWiki requirements
		imagemagick \
		# Extension:EmbedVideo
		ffmpeg \
		# Extension:SyntaxHighlight
		python3 \
		# Extension:Thumbro
		libvips-tools \
		webp \
	;

# Create required directories
RUN install -d -o www-data -g www-data /var/www/mediawiki

WORKDIR /var/www/mediawiki

# Copy built application files and python packages from the builder stage
# Ownership is set on copy rather than by a separate chown -R pass, which
# has to walk all ~77k files and adds up to a minute per stage.
COPY --from=builder --chown=www-data:www-data /var/www/mediawiki /var/www/mediawiki
COPY --from=builder /opt/venv /opt/venv
ENV PATH="/opt/venv/bin:$PATH"
# Create a symlink to ensure MediaWiki finds pygmentize
RUN ln -s /opt/venv/bin/pygmentize /usr/local/bin/pygmentize

# Copy PHP configs. After the tree, so changing one doesn't rebuild the tree's
# layer and make every node pull it again.
COPY ./config/php-config.ini /usr/local/etc/php/conf.d/php-config.ini
COPY ./config/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY ./config/zzz-fpm-pool.conf /usr/local/etc/php-fpm.d/zzz-fpm-pool.conf
RUN echo 'memory_limit = 512M' >> /usr/local/etc/php/conf.d/docker-php-memlimit.ini; \
	echo 'max_execution_time = 60' >> /usr/local/etc/php/conf.d/docker-php-executiontime.ini;

# Copy final configs
COPY --chown=www-data:www-data ./config/LocalSettings.php /var/www/mediawiki/LocalSettings.php
COPY --chown=www-data:www-data ./config/settings /var/www/mediawiki/settings
COPY --chown=www-data:www-data ./resources /var/www/mediawiki/resources

USER www-data

CMD ["php-fpm"]
