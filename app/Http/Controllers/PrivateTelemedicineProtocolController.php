<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\PrivateTelemedicineProtocols;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class PrivateTelemedicineProtocolController extends Controller
{
    private const HEADERS=['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer','X-Robots-Tag'=>'noindex, nofollow'];

    public function index(Request $request, PrivateTelemedicineProtocols $protocols)
    {
        return response()->view('registration.private.protocol-history',$protocols->history($request->user()),200,self::HEADERS);
    }

    public function show(Request $request, int $record, PrivateTelemedicineProtocols $protocols)
    {
        return response()->view('registration.private.protocol',$protocols->view($request->user(),$record),200,self::HEADERS);
    }

    public function store(Request $request, int $record, PrivateTelemedicineProtocols $protocols)
    {
        try {
            $protocols->store($request->user(),$record,$request->only([
                'outcome','attested','identity_confirmed','consent_confirmed','complaints','consultation_summary','recommendations','noncompletion_reason',
            ]));
        } catch (ValidationException $e) {
            if ($request->expectsJson()) throw $e;
            // Fixed target, no withInput(), and never echo a submitted clinical value.
            return redirect()->route('registration.private.protocol.show',$record,303,self::HEADERS)
                ->withErrors(['protocol'=>'Проверьте обязательные поля и выбранный исход. Текст не сохранён.']);
        }
        return redirect()->route('registration.private.protocol.show',$record,303,self::HEADERS);
    }
}
