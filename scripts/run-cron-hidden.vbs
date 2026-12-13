' Launch cron-jobs.bat with a hidden console window.
'
' Task Scheduler starts this through:
'   wscript.exe //B "<install dir>\scripts\run-cron-hidden.vbs"
' Window style 0 = hidden, so the every-minute job never flashes a
' black console window on the classroom projector.
'
' Wait = True keeps the task in the "Running" state while php works,
' which (together with MultipleInstances=IgnoreNew) prevents overlap.
Set fso = CreateObject("Scripting.FileSystemObject")
Set sh  = CreateObject("WScript.Shell")
scriptDir = fso.GetParentFolderName(WScript.ScriptFullName)
sh.Run """" & scriptDir & "\cron-jobs.bat""", 0, True
