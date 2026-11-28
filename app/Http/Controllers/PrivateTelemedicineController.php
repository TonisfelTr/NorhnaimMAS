<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\PrivateTelemedicineSessions;
use Illuminate\Http\Request;

final class PrivateTelemedicineController extends Controller
{
    private function role(Request $request): string
    {
        // Role is defined by the route, never by client input.
        return $request->routeIs('registration.private.video.*')?'doctor':'patient';
    }

    private const HEADERS = ['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer','X-Robots-Tag'=>'noindex, nofollow'];

    public function show(Request $request, int $record, PrivateTelemedicineSessions $sessions)
    {
        return response()->view('registration.private.video',$sessions->view($request->user(),$record,$this->role($request)),200,self::HEADERS);
    }

    public function prepare(Request $request, int $record, PrivateTelemedicineSessions $sessions)
    {
        $sessions->prepare($request->user(),$record);
        return redirect()->route('registration.private.video.show',$record,303,self::HEADERS);
    }

    public function join(Request $request, int $record, PrivateTelemedicineSessions $sessions)
    {
        $url=$sessions->join($request->user(),$record,$this->role($request));
        return redirect()->away($url,303,self::HEADERS);
    }
}
