<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\RegistrationRegistryMonitoring;
use App\Services\RegistrationRegistryReview;
use Illuminate\Http\Request;

final class RegistrationRegistryMonitoringController extends Controller
{
    public function index(Request $request,RegistrationRegistryReview $registry,RegistrationRegistryMonitoring $monitor)
    {
        $actor=$request->user();
        $registry->authorize($actor);
        abort_unless($monitor->available(),503,'Контроль действующих аккаунтов пока не подключён.');
        $doctors=$monitor->doctors($actor)->orderBy('id')->paginate(20,['*'],'doctors_page')
            ->through(fn ($row)=>$monitor->doctorReport($row));
        $organizations=$monitor->organizations($actor)->orderBy('id')->paginate(20,['*'],'organizations_page')
            ->through(fn ($row)=>$monitor->organizationReport($row));
        $notice=\Illuminate\Support\Facades\Schema::hasTable('notifications')
            ? $actor->notifications()->where('type',RegistrationRegistryMonitoring::NOTICE_TYPE)->latest()->first() : null;
        return response()->view('registration.registry-monitoring',compact('doctors','organizations','notice'))
            ->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer');
    }
}
