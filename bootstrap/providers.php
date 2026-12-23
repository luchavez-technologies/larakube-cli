<?php

use App\Providers\AppServiceProvider;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\Validation\ValidationServiceProvider;
use LaraKube\Frameworks\FrameworksServiceProvider;
use Saloon\Laravel\SaloonServiceProvider;

return [
    AppServiceProvider::class,
    TranslationServiceProvider::class,
    ValidationServiceProvider::class,
    SaloonServiceProvider::class,
    // Laravel Zero discovers no package providers; this one registers each framework's Dockerfile views.
    FrameworksServiceProvider::class,
];
