<?php
return new class extends Migration {
    public function up(): void {
        Schema::table('members', function (Blueprint $table) {
            $table->string('preferred_name')->nullable();
        });
    }
    public function down(): void {
        Schema::table('members', function (Blueprint $table) {
            $table->dropColumn('preferred_name');
        });
    }
};
