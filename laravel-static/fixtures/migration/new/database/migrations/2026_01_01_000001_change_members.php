<?php
return new class extends Migration {
    public function up(): void {
        Schema::table('members', function (Blueprint $columns) {
            $columns->dropColumn(['nickname', 'old_status']);
            $columns->renameColumn('display_name', 'public_name');
            $columns->dropColumn(config('example.columns'));
        });
    }
    public function down(): void {
        Schema::table('members', function (Blueprint $table) {
            $table->dropColumn('untouched');
        });
    }
};
