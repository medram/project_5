<?php

namespace App\Http\Controllers;

use App\Http\Requests\Installation\InstallRequest;
use App\Services\Installation\InstallationFailure;
use App\Services\Installation\InstallationLock;
use App\Services\Installation\InstallationReadiness;
use App\Services\Installation\Installer;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

final class InstallationController extends Controller
{
    public function show(InstallationReadiness $readiness): View
    {
        $driver = old('db_driver', 'sqlite');

        return view('install', [
            'armed' => true,
            'checks' => $readiness->checks(is_string($driver) ? $driver : null),
            'drivers' => $readiness->availableDrivers(),
            'origin' => request()->getSchemeAndHttpHost(),
        ]);
    }

    public function store(InstallRequest $request, InstallationLock $lock, Installer $installer): Response
    {
        return $lock->run($request->validated('setup_key'), function () use ($request, $installer): Response {
            try {
                $installer->install($request->validated(), $request->getSchemeAndHttpHost());

                return response()->view('install', ['complete' => true]);
            } catch (InstallationFailure $error) {
                $response = redirect('/install')
                    ->withErrors(['installation' => $error->getMessage()])
                    ->withInput($request->except(['setup_key', 'db_password', 'admin_password', 'admin_password_confirmation']));
                $response->headers->set('Location', '/install');

                return $response;
            }
        });
    }
}
