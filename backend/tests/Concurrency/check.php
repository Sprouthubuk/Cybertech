<?php
require __DIR__."/../../vendor/autoload.php";
$app = require __DIR__."/../../bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\{User, Competition, Ticket, WalletTransaction};
$d = json_decode(file_get_contents($argv[1] ?? '/tmp/race.json'), true);
$c = Competition::find($d['comp']);
echo "A tickets issued on 10-cap drop: ".$c->tickets()->count()." (must be <= 10), dup numbers: ".($c->tickets()->count() - $c->tickets()->distinct('number')->count('number'))."\n";
$w = User::where('email','race0@example.com')->first();
echo "B wallet balance: {$w->wallet_pence} (>=0), sum of tx: ".WalletTransaction::where('user_id',$w->id)->sum('amount_pence')." (start 500 => balance should equal 500 + sum)\n";
echo "C free tickets for race11: ".Ticket::where('competition_id',$d['free'])->whereHas('user', fn($q)=>$q->where('email','race11@example.com'))->count()." (must be 1)\n";
$u = User::where('email','race12@example.com')->first();
echo "E race12 points {$u->points}, tier {$u->tier}, tier bonuses paid: ".WalletTransaction::where('user_id',$u->id)->where('type','tier_bonus')->count()." amounts: ".WalletTransaction::where('user_id',$u->id)->where('type','tier_bonus')->pluck('amount_pence')->implode(',')."\n";
