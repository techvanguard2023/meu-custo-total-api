<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\EnforcesPlanLimits;
use App\Http\Controllers\Controller;
use App\Services\Telegram\TelegramAttendance;
use Illuminate\Http\Request;

/** Integrações → Telegram → Atendimento pelo bot (Pro, só o dono). Ver TelegramAttendance. */
class TelegramAttendanceController extends Controller
{
    use EnforcesPlanLimits;

    public function __construct(private TelegramAttendance $attendance) {}

    public function enable(Request $request)
    {
        $this->requirePro($request, 'Telegram');
        $company = $this->attendance->enable($request->user()->company);

        return response()->json(TelegramController::attendancePayload($company));
    }

    public function disable(Request $request)
    {
        $this->requirePro($request, 'Telegram');
        $company = $this->attendance->disable($request->user()->company);

        return response()->json(TelegramController::attendancePayload($company));
    }
}
