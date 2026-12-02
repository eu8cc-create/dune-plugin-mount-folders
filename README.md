# mount_folders — плагин Dune HD

Готовый ZIP для установки — в разделе [Releases](../../releases).

Плагин для Android-прошивок Dune HD, который монтирует внутренние папки плеера
в папку `dune` на внешнем накопителе и умеет снимать эти монтирования.

Монтируются те же пять папок, что и в скриптах `mount_115.bat` / `mount_152.bat`:

| Источник | Назначение |
|---|---|
| `$FS_PREFIX/flashdata` | `<накопитель>/dune/flashdata` |
| `$FS_PREFIX/config` | `<накопитель>/dune/config` |
| `$FS_PREFIX/tmp` | `<накопитель>/dune/tmp` |
| `$FS_PREFIX/firmware` | `<накопитель>/dune/firmware` |
| `$FS_PREFIX/firmware_ext` | `<накопитель>/dune/firmware_ext` |

`$FS_PREFIX` на Android-прошивке — это `/data/data/com.dunehd.app`.

## Что в пакете

```
mount_folders/
  dune_plugin.xml            манифест плагина
  main.php                   экран и обработка кнопок
  mount_folders.sh           сценарий монтирования (запускается от root)
  icons/icon.png             иконка плагина
```

## Установка

### Вариант 1. Из ZIP

1. Соберите архив: `powershell -ExecutionPolicy Bypass -File build.ps1`
   (получится `dune_plugin_mount_folders.zip`).
2. Скопируйте ZIP на флешку/накопитель, который видит плеер.
3. В файловом браузере плеера откройте ZIP — штатный установщик поставит плагин.
4. Плагин появится в «Приложения» → «DUNE HD» → «Монтирование папок».

### Вариант 2. adb push (для разработки)

```sh
adb connect <IP>:5555
adb root
adb push mount_folders /data/data/com.dunehd.app/flashdata/plugins/
adb shell 'chown -R system:system /data/data/com.dunehd.app/flashdata/plugins/mount_folders'
adb shell am force-stop com.dunehd.app
```

## Как пользоваться

Откройте «Монтирование папок». На экране:

- строка состояния — какая папка назначения выбрана и что уже смонтировано;
- **Монтировать папки** — выполняет bind-mount всех пяти папок;
- **Демонтировать папки** — снимает монтирования в обратном порядке;
- **Обновить состояние** — перечитывает `/proc/mounts`.

Уже смонтированные папки повторно не монтируются (пропускаются).
Состояние проверяет сам root-сценарий в той же среде, где выполняются
`mount`/`umount`, поэтому оно соответствует реальным монтированиям.

## Как выбирается папка назначения

Плагин ищет подключённые накопители: сначала `mount_path` из
`/tmp/run/storage_list.xml`, затем `/storage/*`, `/mnt/media_rw/*` и т.п.

Если на накопителе уже есть папка `dune`, используется она (предпочтение —
внешний накопитель с подпапкой `flashdata`). Если папки `dune` нет, плагин
берёт первый подходящий накопитель, создаёт на нём папку `dune` и монтирует
в неё все пять папок. Выбранный путь запоминается в

```
/flashdata/plugins_data/mount_folders/base.txt
```

Если накопитель заменили и сохранённый путь больше не существует, плагин
снова выберет подходящий автоматически.

## Требования

- Android-прошивка Dune HD с `/system/dunehd/dunehd_service` (r24/r25).
- Подключённый накопитель; папка `dune` создаётся автоматически.
- Монтирование выполняется от root через `dunehd_service`, поэтому плагину
  не нужны права root у самого PHP-процесса.

## Логи

- Лог плагина: `/tmp/run/mount_folders.log`
- Лог shell-сценария: `/tmp/run/mount_folders_script.log`

Посмотреть:

```sh
adb shell tail -100 /tmp/run/mount_folders.log
adb shell tail -100 /tmp/run/mount_folders_script.log
```

## Если не работает

| Симптом | Что проверить |
|---|---|
| «Папка назначения: не найдена» |Подключён ли накопитель, есть ли на нём папка `dune` |
| «mount не выполнен» | Есть ли `/system/dunehd/dunehd_service`; лог сценария |
| «umount не выполнен» | Не держит ли папку SMB-клиент; попробуйте ещё раз (сценарий делает lazy-umount) |
| Плагин не появился в «Приложения» | Установлен ли он в `flashdata/plugins`; перезапустите приложение |

## Пересборка ZIP

```powershell
powershell -ExecutionPolicy Bypass -File build.ps1
```
