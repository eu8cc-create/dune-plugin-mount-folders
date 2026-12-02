#!/system/bin/sh
#
# mount_folders.sh — bind-mount внутренних папок Dune HD на внешний накопитель.
#
# Использование:
#   sh mount_folders.sh mount  <FS_PREFIX> <BASE>
#   sh mount_folders.sh umount <FS_PREFIX> <BASE>
#
# <BASE> — это папка "dune" на накопителе, например /storage/9E0E-6EC0/dune.
# Скрипт запускается от root (через dunehd_service do), поэтому может
# создавать каталоги и выполнять mount/umount.
#
# Формат вывода для плагина:
#   DETAIL|<папка>|ok|skip|err|<текст>
#   SUMMARY|<успешно>|<пропущено>|<ошибок>

PATH=/system/bin:/system/xbin:/sbin:/bin:$PATH

ACTION="$1"
PREFIX="$2"
BASE="$3"
LOG=/tmp/run/mount_folders_script.log
FOLDERS="flashdata config tmp firmware firmware_ext"

echo "=== $ACTION prefix=$PREFIX base=$BASE" >> "$LOG" 2>/dev/null

if [ -z "$PREFIX" ] || [ -z "$BASE" ] || [ "$BASE" = "/" ]; then
    echo "DETAIL|all|err|не заданы PREFIX или BASE"
    echo "SUMMARY|0|0|1"
    exit 0
fi

is_mounted()
{
    _point="$1"
    _real=$(readlink -f "$_point" 2>/dev/null)
    while read -r _dev _mnt _rest; do
        if [ "$_mnt" = "$_point" ]; then
            return 0
        fi
        if [ -n "$_real" ] && [ "$_mnt" = "$_real" ]; then
            return 0
        fi
    done < /proc/mounts
    return 1
}

do_mount()
{
    _ok=0
    _skip=0
    _fail=0

    if [ ! -d "$BASE" ]; then
        mkdir -p "$BASE" 2>>"$LOG"
        if [ ! -d "$BASE" ]; then
            echo "DETAIL|all|err|не удалось создать $BASE"
            echo "SUMMARY|0|0|1"
            return
        fi
    fi

    for _name in $FOLDERS; do
        _src="$PREFIX/$_name"
        _dst="$BASE/$_name"

        if [ ! -d "$_src" ]; then
            echo "DETAIL|$_name|err|нет исходной папки $_src"
            _fail=$((_fail + 1))
            continue
        fi

        if is_mounted "$_dst"; then
            echo "DETAIL|$_name|skip|уже смонтировано"
            _skip=$((_skip + 1))
            continue
        fi

        if [ ! -d "$_dst" ]; then
            mkdir -p "$_dst" 2>>"$LOG"
        fi

        if mount -o bind "$_src" "$_dst" 2>>"$LOG"; then
            :
        elif mount "$_src" "$_dst" 2>>"$LOG"; then
            :
        else
            echo "DETAIL|$_name|err|mount не выполнен"
            _fail=$((_fail + 1))
            continue
        fi

        if is_mounted "$_dst"; then
            echo "DETAIL|$_name|ok|$_dst"
            _ok=$((_ok + 1))
        else
            echo "DETAIL|$_name|err|точка монтирования не появилась"
            _fail=$((_fail + 1))
        fi
    done

    echo "SUMMARY|$_ok|$_skip|$_fail"
}

do_umount()
{
    _ok=0
    _skip=0
    _fail=0

    # Обратный порядок: сначала вложенные/системные, потом данные.
    for _name in firmware_ext firmware tmp config flashdata; do
        _dst="$BASE/$_name"

        if ! is_mounted "$_dst"; then
            echo "DETAIL|$_name|skip|не смонтировано"
            _skip=$((_skip + 1))
            continue
        fi

        if umount "$_dst" 2>>"$LOG"; then
            echo "DETAIL|$_name|ok|отмонтировано"
            _ok=$((_ok + 1))
        elif umount -l "$_dst" 2>>"$LOG"; then
            echo "DETAIL|$_name|ok|отмонтировано (lazy)"
            _ok=$((_ok + 1))
        else
            echo "DETAIL|$_name|err|umount не выполнен"
            _fail=$((_fail + 1))
        fi
    done

    echo "SUMMARY|$_ok|$_skip|$_fail"
}

do_status()
{
    for _name in $FOLDERS; do
        _dst="$BASE/$_name"
        if is_mounted "$_dst"; then
            echo "STATE|$_name|1"
        else
            echo "STATE|$_name|0"
        fi
    done
}

case "$ACTION" in
    mount)
        do_mount
        ;;
    umount)
        do_umount
        ;;
    status)
        do_status
        ;;
    *)
        echo "DETAIL|all|err|неизвестное действие: $ACTION"
        echo "SUMMARY|0|0|1"
        ;;
esac

exit 0
