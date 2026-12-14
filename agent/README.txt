PRIMIS OFFICE ATTENDANCE AGENT
==============================

What it does
------------
The live PRIMIS server (tasksmis.pwani.go.tz) cannot reach the fingerprint devices on the office network.
This small program runs on a PC in the office that is on 24/7 and on the same network as the devices:
  - every minute it checks in with PRIMIS and does anything asked from PRIMIS
    (Download punches now, Test connection, Send employees to the device);
  - every 5 minutes it downloads the new punches from every device and sends them to PRIMIS.
It only makes outgoing HTTPS connections; nothing has to be opened on the office network or router.
Every message is signed with a secret key, so nobody else can send punches to PRIMIS.

Files in this folder
--------------------
  primis-agent.php           the agent
  zk_client.php              talks to the ZKTeco devices
  agent-config.example.php   settings to copy
  run-agent.bat              started by Windows Task Scheduler
  setup-agent.bat / .ps1     one-click setup on the office PC (see QUICK SETUP)
  (it creates agent.log, agent-state.json and agent.lock itself)


QUICK SETUP (recommended)
=========================
A. On the SERVER (once) - create the shared key and switch the agent mode on (prints the key: copy it):
     cd /var/www/html/tasksmis/config && K=$(php -r "echo bin2hex(random_bytes(32));") && printf "<?php\nreturn ['mode' => 'agent', 'agent_key' => '%s'];\n" "$K" > attendance.php && chown root:apache attendance.php && chmod 640 attendance.php && echo "AGENT KEY: $K"
   In PRIMIS: Attendance > Configuration > Devices: add the device with its IP address AS SEEN FROM THE OFFICE PC,
   port 4370, Active.
B. On the OFFICE PC:
     1. Install PHP: download "VS16 x64 Non Thread Safe" (Zip) of PHP 8.3 from https://windows.php.net/download/
        and unzip it so that C:\php\php.exe exists.
     2. Unzip this primis-agent folder anywhere (e.g. the Desktop).
     3. Double-click setup-agent.bat, allow administrator rights, paste the agent key when asked (it is not shown).
   The setup switches on what PHP needs, installs the agent in C:\primis-agent, checks the clock, runs a test and
   creates the scheduled task (every minute, also when nobody is logged in). Safe to run again.


ONE-TIME SETUP (by hand - what setup-agent.bat does for you)
==============

1. On the SERVER (once)
   a) Create the shared key (copy the 64 characters it prints):
        php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
   b) Create config/attendance.php from the example and set:
        'mode'      => 'agent',
        'agent_key' => '<the 64 characters>',
   c) In PRIMIS: Attendance > Configuration > Devices: each device with its IP address AS SEEN FROM THE OFFICE PC
      (e.g. 192.168.1.201), port 4370, protocol and comm key, Active.

2. On the OFFICE PC: install PHP (once)
   a) Download "PHP 8.x - VS16 x64 Non Thread Safe" (zip) from https://windows.php.net/download/
   b) Unzip it to C:\php
   c) In C:\php copy php.ini-production to php.ini, open php.ini in Notepad and:
        - remove the ; in front of extension_dir and give the FULL path:   extension_dir = "C:\php\ext"
          (a relative "ext" fails when Task Scheduler runs the agent)
        - remove the ; in front of:   extension=curl
        - remove the ; in front of:   extension=openssl
   d) Check:  open Command Prompt and run   C:\php\php.exe -v    (it shows the PHP version)

3. On the OFFICE PC: install the agent
   a) Copy this folder to C:\primis-agent
   b) Copy agent-config.example.php to agent-config.php and open it in Notepad:
        'server' => 'https://tasksmis.pwani.go.tz',
        'key'    => '<the same 64 characters as on the server>',
        'name'   => 'OFFICE-PC'      (any name you like; it is shown in PRIMIS)
   c) If PHP is not in C:\php, change the PHP= line in run-agent.bat.
   d) Test it: double-click run-agent.bat (or run it in Command Prompt).
      It should print the devices' punches, e.g.  "Main entrance: 1520 punches read, 1520 sent, 1520 new".
      In PRIMIS, Attendance > Configuration > Devices shows "Office PC: Online".

4. On the OFFICE PC: run it every minute (Command Prompt "Run as administrator"):
      schtasks /Create /TN "PRIMIS attendance agent" /TR "C:\primis-agent\run-agent.bat" /SC MINUTE /MO 1 /RU SYSTEM /F
   It now runs every minute, also after a restart and when nobody is logged in.

5. The PC clock must be right (automatic time). A clock more than 5 minutes off is refused by PRIMIS.


IF SOMETHING IS WRONG
=====================
  - Look at C:\primis-agent\agent.log : every run and every error is written there.
  - "The signature does not match"    -> the key in agent-config.php is not the same as on the server.
  - "request time ... more than 5 minutes off" -> set the PC clock to automatic time.
  - "Cannot reach PRIMIS"              -> no internet, or a wrong server address.
  - "Cannot reach the device at ..."   -> the device is off, unplugged, or its IP address changed
                                          (fix it in PRIMIS: Attendance > Configuration > Devices).
  - PRIMIS shows "Office PC: Offline"  -> the PC is off, has no internet, or the scheduled task is not running:
                                          Task Scheduler > "PRIMIS attendance agent".
  - To stop it:   schtasks /Delete /TN "PRIMIS attendance agent" /F
