<?php

use App\Apps\AppVersionLabel;
use LaraKube\AppSchema\AppSpec;

function appVersionLabelSpec(string $extra = ''): AppSpec
{
    $yaml = <<<YAML
schema: 1
name: Widget
slug: widget
version: 1.0.0
category: utility
description: Test label app
{$extra}images:
  app:
    repository: example/widget
    tag: 1.0.0
components:
  - name: widget
hosts:
  - prefix: widget
    port: 8080
    paths: ["/"]
YAML;

    return AppSpec::fromYaml($yaml);
}

test('a package that names its app version reads as the app version beside the package release', function (): void {
    expect(AppVersionLabel::for(appVersionLabelSpec("app_version: 2.47.7\n")))->toBe('2.47.7 (package 1.0.0)');
});

test('a package without an app version reads as its package version', function (): void {
    expect(AppVersionLabel::for(appVersionLabelSpec()))->toBe('v1.0.0');
});
