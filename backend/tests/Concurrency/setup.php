<?php
require __DIR__."/../../vendor/autoload.php";
$app = require __DIR__."/../../bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\{User, Competition, WalletTransaction};
if (app()->environment('production')) { fwrite(STDERR, "Refusing to run in production.\n"); exit(1); }
$users = [];
for ($i = 0; $i < 20; $i++) {
    $u = User::query()->firstOrCreate(['email' => "race$i@example.com"], ['name' => "Race $i", 'username' => "race$i", 'password' => 'password', 'date_of_birth' => '1990-01-01']);
    $u->tokens()->delete();
    WalletTransaction::where('user_id', $u->id)->delete();
    $u->forceFill(['points' => 0, 'tier' => 'bronze', 'wallet_pence' => 0])->save();
    $users[] = $u->createToken('race')->plainTextToken;
}
$c = Competition::create(['type' => 'rapid', 'slug' => 'race-'.uniqid(), 'title' => 'Race drop', 'price_pence' => 149, 'max_tickets' => 10, 'bundles' => [], 'status' => 'live', 'opens_at' => now()->subDay(), 'closes_at' => now()->addDay(), 'skill_question' => 'Q', 'skill_options' => ['A', 'B'], 'skill_answer' => 0]);
$free = Competition::create(['type' => 'free', 'slug' => 'racefree-'.uniqid(), 'title' => 'Race free', 'price_pence' => 0, 'max_tickets' => null, 'instant_win_range' => 100, 'status' => 'live', 'opens_at' => now()->subDay(), 'closes_at' => now()->addDay(), 'skill_question' => 'Q', 'skill_options' => ['A', 'B'], 'skill_answer' => 0]);
$big = Competition::create(['type' => 'vault', 'slug' => 'racebig-'.uniqid(), 'title' => 'Race big', 'price_pence' => 349, 'max_tickets' => 2000, 'bundles' => [['qty' => 10, 'price_pence' => 3199]], 'status' => 'live', 'opens_at' => now()->subDay(), 'closes_at' => now()->addDay(), 'skill_question' => 'Q', 'skill_options' => ['A', 'B'], 'skill_answer' => 0]);
$w = User::query()->where('email', 'race0@example.com')->first(); $w->forceFill(['wallet_pence' => 500, 'points' => 0, 'tier' => 'bronze'])->save();
echo json_encode(['tokens' => $users, 'comp' => $c->id, 'free' => $free->id, 'big' => $big->id]);
