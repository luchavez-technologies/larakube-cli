# Source Control
.git
.github
.gitlab-ci.yml

# LaraKube Infrastructure
.infrastructure
!.infrastructure/**/local-ca.pem
!.infrastructure/conf/
.infrastructure/k8s/overlays/local/
.larakube.json
.larakube/

# Docker & Container Files
Dockerfile*
docker-*.yml
.dockerignore

# Secrets & Environment
.env*

# Next.js build output — rebuilt inside the image; never ship the host's copy.
.next
@if($config->framework === \App\Enums\AppFramework::WORDPRESS)

# WordPress uploads live on a volume, never in the image.
web/app/uploads/*
@endif

@if($config->framework === \App\Enums\AppFramework::DOTNET)
# Build output: the image restores and publishes it itself.
bin
obj
@elseif($config->framework === \App\Enums\AppFramework::LARAVEL_RUST)
# Build output: the image compiles for its own platform.
target
@elseif($config->framework === \App\Enums\AppFramework::SPRINGBOOT)
# Build output and Gradle's cache: the image builds the jar itself.
build
.gradle
@endif
@if($config->framework?->usesNpm())
# Dependencies and build output: the image runs `npm ci` and the build itself.
# A host node_modules copied over them carries the wrong platform's binaries.
node_modules
dist
build
.astro
.docusaurus
@else
# vendor/ ships in the image: every build path runs composer install first
# (CI jobs and cloud:deploy alike), and the deploy stage copies the context.
# node_modules never does: the assets stage runs `npm ci` itself, so a host copy
# only slows the build and bloats the image.
node_modules
@endif
@if($config->framework?->rebuildScripts())

# Vite HMR marker. If this ships in an image, the app loads its assets from the
# local Vite dev server instead of the built files.
public/hot
# The Go starter's rebuild-on-save output.
storage/framework/air*
@endif
@unless($config->framework !== null && ! $config->framework->isPhp())

# Laravel Specifics
# Vite HMR marker. If this ships in an image, Laravel's Vite directive serves
# every asset URL from the local Vite dev server instead of the built
# manifest — breaking assets in production. It's dev-only and must never ship.
public/hot

storage/framework/cache/*
storage/framework/sessions/*
storage/framework/views/*
storage/logs/*
!storage/framework/cache/.gitignore
!storage/framework/sessions/.gitignore
!storage/framework/views/.gitignore
!storage/logs/.gitignore
@endunless
