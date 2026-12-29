<?php
throw new RuntimeException('This file is static fixture text and must never execute.');
DB::table('members')->where('nickname', 'synthetic')->select('id', 'display_name')->get();
DB::table('members')->select('untouched')->get();
DB::table('other')->where('old_status', 'synthetic')->get();
// DB::table('members')->where('unused', 1);
DB::table('members')->pluck('nickname');
DB::table('members')->get(['display_name'])->pluck('old_status');
