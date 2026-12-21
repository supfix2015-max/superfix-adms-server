<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADMS admission gate. ZKTeco terminals initiate outbound requests from
 * arbitrary/dynamic WAN IPs (e.g., DU behind carrier-grade NAT).
 * A serial allowlist is required; an IP allowlist is optional.
 *
 * WARNING: serial numbers (and IP addresses) are not authentication.
 * ZKTecoService enforces device tokens separately when supported.
 */
class AdmsPilotGate
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('adms_pilot.enabled') !== true) {
            return response('ADMS PILOT DISABLED', Response::HTTP_FORBIDDEN);
        }

        $serial = trim((string) (
            $request->query('SN')
            ?: $request->query('sn')
            ?: $request->input('SN', '')
        ));
        $serials = config('adms_pilot.serials', []);
        $explicitlyAllowed = $serial !== '' && in_array($serial, $serials, true);
        $historicallyRegistered = false;

        // Allow original registered devices when explicitly enabled.
        // No blanket wildcard. The source login is SELECT only.
        if (! $explicitlyAllowed && $serial !== ''
            && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $serial)
            && config('adms_pilot.allow_historical', false)) {
            $historicallyRegistered = Cache::store('file')->remember(
                'adms_pilot_original_device_'.hash('sha256', $serial),
                120,
                static fn (): bool => DB::connection('legacy_sqlsrv')
                    ->table('dbo.Device')
                    ->where('DeviceSerialNumber', $serial)
                    ->exists()
            );
        }

        // Empty IP list = no network restriction. Source IP changes with NAT.
        $ips = config('adms_pilot.ips', []);
        if ($ips !== [] && ! in_array($request->ip(), $ips, true)) {
            return response('ADMS NETWORK DENIED', Response::HTTP_FORBIDDEN);
        }

        $legacy=$explicitlyAllowed || $historicallyRegistered;
        if (!$request->is('iclock/*')) {
            return $legacy ? $next($request) : response('ADMS DEVICE DENIED',403);
        }
        if ($serial==='' || ($request->query('SN')!==null && $request->query('sn')!==null
            && $request->query('SN')!==$request->query('sn'))) return response('Invalid serial',403);
        if (!$legacy && (!$request->query('SN') && !$request->query('sn')
            || !\App\Services\TerminalPolicy::valid($serial)
            || strcasecmp($request->getHost(),'at1.superfix.ae')!==0)) return response('ADMS DEVICE DENIED',403);
        if (!\App\Services\TerminalRegistry::contact($request,$serial,$legacy)) {
            return response('ADMS DEVICE DENIED',403);
        }
        $request->attributes->set('terminal_serial',$serial);
        return $next($request);
    }
}
