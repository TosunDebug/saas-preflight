<?php
throw new RuntimeException('Fixture source is never executed.');
__('messages.welcome', ['name' => $user]);
trans('messages.only_english');
__('vendor::messages.welcome');
// __('messages.fake_php');
$example = "__('messages.fake_php')";
