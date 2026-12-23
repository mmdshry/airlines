<?php

namespace App\Http\Middleware;

use App\Models\GameMatch;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMatchParticipant
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return redirect()->route('login');
        }

        $matchParam = $request->route('match');
        $match = $matchParam instanceof GameMatch
            ? $matchParam
            : GameMatch::find($matchParam);

        if (! $match) {
            abort(404, 'مسابقه مورد نظر یافت نشد.');
        }

        $airline = $user->airlineForMatch($match);
        if (! $airline) {
            return redirect()
                ->route('matches.lobby', $match)
                ->with('error', 'شما هنوز وارد این مسابقه نشده‌اید.');
        }

        $request->attributes->set('current_match', $match);
        $request->attributes->set('current_airline', $airline);

        return $next($request);
    }
}
