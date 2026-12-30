<?php
require __DIR__.'/../delta_raman_trial.php';
function rtCheck($condition,$why){if(!$condition) throw new RuntimeException($why);}
$admin=123;
$from_id=123;
$userInfo=['isAdmin'=>true];
$isChildBot=false;
rtCheck(deltaRamanIsAdmin(123),'owner must have access');
rtCheck(deltaRamanSettingsRow()[0]['callback_data']==='rt:a:home','settings callback');
rtCheck(deltaRamanIsCallback('rt:claim:1'),'trial namespace');
rtCheck(!deltaRamanIsCallback('getTestAccount'),'legacy trial unaffected');
rtCheck(!deltaRamanIsCallback('mainMenu'),'main start unaffected');
$isChildBot=true;
rtCheck(!deltaRamanIsAdmin(123),'child owner denied');
rtCheck(deltaRamanMainRows()===[],'child menu has no trial');
rtCheck(deltaRamanSettingsRow()===[],'child settings have no trial');
$currentBotInstanceId=73;
rtCheck(deltaRamanSettingsRow()[0]['callback_data']==='rtc:summary','child quota summary');
rtCheck(!deltaRamanIsCallback('rtc:summary'),'child never gets mother admin callbacks');
$userInfo=['isAdmin'=>false];$from_id=200;
rtCheck(deltaRamanSettingsRow()===[],'ordinary user cannot see quota settings');
$bot=file_get_contents(__DIR__.'/../bot.php');
$config=file_get_contents(__DIR__.'/../config.php');
rtCheck(strpos($bot,'if(deltaRamanHandle()) exit;')>strpos($bot,'if($userInfo[\'phone\'] == null'),'route after phone gate');
rtCheck(str_contains($bot,'sendMessage($mainValues[\'start_message\'],getMainKeys());'),'start creates new message');
rtCheck(str_contains($config,'array_merge($mainKeys, deltaRamanMainRows())'),'real main menu hook');
rtCheck(str_contains($config,'deltaRamanSettingsRow(),'),'real settings hook');
echo "Raman PHP integration checks OK\n";
