<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assinafy_connections', function (Blueprint $table): void {
            $table->id();
            $table->morphs('owner');
            $table->string('account_id')->index();
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->json('scopes');
            $table->timestamp('expires_at');
            $table->string('webhook_endpoint_id')->nullable();
            $table->text('webhook_secret')->nullable();
            $table->timestamps();

            $table->unique(['owner_type', 'owner_id', 'account_id'], 'assinafy_connections_owner_account_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assinafy_connections');
    }
};
