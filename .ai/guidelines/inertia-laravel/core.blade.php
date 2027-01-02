@scoped(['app/Http/**', 'app/Modules/**', 'routes/**', 'resources/js/**'])
{!! view()->file(
    \Composer\InstalledVersions::getInstallPath('inertiajs/inertia-laravel').'/resources/boost/guidelines/core.blade.php',
    ['assist' => $assist],
)->render() !!}
@endscoped
