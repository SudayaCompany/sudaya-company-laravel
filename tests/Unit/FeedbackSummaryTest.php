<?php

namespace Tests\Unit;

use App\Services\Customers\Feedback;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FeedbackSummaryTest extends TestCase
{
    public function test_public_summary_combines_ratings_without_returning_review_details(): void
    {
        $defaultConnection = DB::getDefaultConnection();
        config([
            'database.connections.feedback_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
            'database.default' => 'feedback_test',
        ]);
        DB::purge('feedback_test');

        try {
            Schema::create('orders', function (Blueprint $table): void {
                $table->string('outlet_id');
                $table->unsignedTinyInteger('feedback_rating')->nullable();
            });
            Schema::create('outlet_feedback', function (Blueprint $table): void {
                $table->string('outlet_id');
                $table->unsignedTinyInteger('rating');
            });

            DB::table('orders')->insert([
                ['outlet_id' => 'outlet-a', 'feedback_rating' => 5],
                ['outlet_id' => 'outlet-a', 'feedback_rating' => 3],
                ['outlet_id' => 'outlet-a', 'feedback_rating' => null],
                ['outlet_id' => 'outlet-b', 'feedback_rating' => 1],
            ]);
            DB::table('outlet_feedback')->insert([
                ['outlet_id' => 'outlet-a', 'rating' => 4],
                ['outlet_id' => 'outlet-b', 'rating' => 1],
            ]);

            $summary = app(Feedback::class)->publicSummary('outlet-a');

            $this->assertSame(['count' => 3, 'average' => 4.0], $summary);
        } finally {
            config(['database.default' => $defaultConnection]);
            DB::purge('feedback_test');
        }
    }
}
