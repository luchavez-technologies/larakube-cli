<?php

namespace App\Services\Tools;

/**
 * One option of a Cluster Tool's init command: what it is called, whether it
 * is an on/off flag, a value or a repeatable value, and how it reads to a
 * person. The spec (ToolInitSpec) lists them per tool; command signatures and
 * the forms Desktop draws both come from here, so they cannot drift apart.
 */
final readonly class InitOption
{
    public const FLAG = 'flag';

    public const VALUE = 'value';

    public const LIST = 'list';

    public const SELECT = 'select';

    /** Options that are the command's own mechanics, not a question for a person. */
    private const MECHANICS = ['context', 'force'];

    /**
     * @param  array<string, string>  $choices
     * @param  array<string, string>|null  $visibleWhen
     */
    private function __construct(
        public string $name,
        public string $kind,
        public string $description,
        public string|bool|null $default = null,
        public array $choices = [],
        public ?array $visibleWhen = null,
        public ?string $customLabel = null,
        public ?int $savesMemoryMb = null,
        public bool $hiddenFromForm = false,
    ) {}

    public static function flag(string $name, string $description, ?string $label = null): self
    {
        return new self($name, self::FLAG, $description, false, customLabel: $label);
    }

    /**
     * @param  array<string, string>  $choices
     */
    public static function select(string $name, string $description, array $choices, ?string $default = null, ?string $label = null): self
    {
        return new self($name, self::SELECT, $description, $default, $choices, customLabel: $label);
    }

    /**
     * @param  array<string, string>  $conditions
     */
    public function visibleWhen(array $conditions): self
    {
        return new self(
            name: $this->name,
            kind: $this->kind,
            description: $this->description,
            default: $this->default,
            choices: $this->choices,
            visibleWhen: $conditions,
            customLabel: $this->customLabel,
            savesMemoryMb: $this->savesMemoryMb,
            hiddenFromForm: $this->hiddenFromForm,
        );
    }

    public function savesMemoryMb(int $mb): self
    {
        return new self(
            name: $this->name,
            kind: $this->kind,
            description: $this->description,
            default: $this->default,
            choices: $this->choices,
            visibleWhen: $this->visibleWhen,
            customLabel: $this->customLabel,
            savesMemoryMb: $mb,
            hiddenFromForm: $this->hiddenFromForm,
        );
    }

    /** Keep on CLI signature/spec (e.g. legacy --no-plex alias) while hiding from UI forms superseded by a select. */
    public function hiddenFromForm(): self
    {
        return new self(
            name: $this->name,
            kind: $this->kind,
            description: $this->description,
            default: $this->default,
            choices: $this->choices,
            visibleWhen: $this->visibleWhen,
            customLabel: $this->customLabel,
            savesMemoryMb: $this->savesMemoryMb,
            hiddenFromForm: true,
        );
    }

    public static function value(string $name, string $description, ?string $default = null): self
    {
        return new self($name, self::VALUE, $description, $default);
    }

    public static function list(string $name, string $description): self
    {
        return new self($name, self::LIST, $description);
    }

    public static function context(): self
    {
        return self::value('context', 'Target a specific kube-context');
    }

    public static function force(): self
    {
        return self::flag('force', 'Skip the confirmation prompt');
    }

    public static function domain(string $description): self
    {
        return self::value('domain', $description);
    }

    public static function vpnOnly(string $description = 'Restrict access via NetBird VPN IP whitelisting'): self
    {
        return self::flag('vpn-only', $description);
    }

    /** Route the host through Cloudflare. Some tools default to it and take `--proxied=0` to opt out. */
    public static function proxied(bool $defaultOn = false): self
    {
        return $defaultOn
            ? self::value('proxied', 'Route the host through Cloudflare Proxy (orange cloud); pass --proxied=0 for DNS-only', '1')
            : self::flag('proxied', 'Route the host through Cloudflare Proxy (orange cloud) instead of DNS-only');
    }

    /** The Laravel signature fragment, e.g. `{--domain= : Base domain}`. */
    public function signature(): string
    {
        $suffix = match ($this->kind) {
            self::LIST => '=*',
            self::VALUE, self::SELECT => '='.($this->default ?? ''),
            default => '',
        };

        return '{--'.$this->name.$suffix.' : '.$this->description.'}';
    }

    public function isMechanics(): bool
    {
        return in_array($this->name, self::MECHANICS, true);
    }

    /**
     * The field a form draws for this option, in the vocabulary `new:frameworks`
     * uses: an on/off flag is a `confirm`, anything else is `text`.
     *
     * @return array<string, mixed>
     */
    public function field(bool $isLocal = false): array
    {
        $field = [
            'key' => lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', $this->name)))),
            // A VALUE option whose default is literally '0' or '1' is a boolean
            // that merely defaults ON instead of off (e.g. --proxied=1 by
            // default, --proxied=0 opts out) — still a checkbox to a person,
            // same as a FLAG, just resolved differently (FrameworkForm knows
            // the '=' in `flag` below means "pass the value", not "pass bare").
            'type' => match (true) {
                $this->kind === self::FLAG => 'confirm',
                $this->kind === self::SELECT => 'select',
                $this->kind === self::VALUE && in_array($this->default, ['0', '1'], true) => 'confirm',
                default => 'text',
            },
            'role' => $this->role(),
            'label' => $this->label(),
            'description' => $this->description,
            'required' => false,
            'flag' => $this->kind === self::FLAG ? "--{$this->name}" : "--{$this->name}=",
        ];

        if ($this->kind === self::LIST) {
            $field['multiple'] = true;
        }

        if ($this->kind === self::SELECT && ! empty($this->choices)) {
            $field['options'] = array_map(
                fn (string|int $val, string $lbl): array => ['value' => (string) $val, 'label' => $lbl],
                array_keys($this->choices),
                array_values($this->choices),
            );
        }

        if ($this->visibleWhen !== null) {
            $field['visibleWhen'] = $this->visibleWhen;
        }

        if ($this->savesMemoryMb !== null) {
            $field['savesMemoryMb'] = $this->savesMemoryMb;
        }

        if ($this->name === 'proxied' && $isLocal) {
            $field['default'] = $this->kind === self::FLAG ? false : '0';
        } elseif ($this->default !== null && $this->default !== '') {
            $field['default'] = $this->default;
        }

        return $field;
    }

    /**
     * Where a form puts it: `host` and `account` have their own controls,
     * `access` is who can reach the tool, and every `option` is a plain choice.
     */
    private function role(): string
    {
        return match ($this->name) {
            'domain', 'alias' => 'host',
            'admin-email' => 'account',
            'vpn-only', 'proxied' => 'access',
            default => 'option',
        };
    }

    private function label(): string
    {
        if ($this->customLabel !== null) {
            return $this->customLabel;
        }

        $label = ucfirst(str_replace('-', ' ', $this->name));

        // "plex" alone (from option names like `no-plex`) means nothing outside
        // LaraKube — spell out "Plex Commons", the same term the option's own
        // description already uses.
        return str_replace(['Sso', 'Vpn', 'Url', 'plex', 'Cloudflare', 'Dns', 'Db'], ['SSO', 'VPN', 'URL', 'Plex Commons', 'Cloudflare', 'DNS', 'Database Engine'], $label);
    }
}
