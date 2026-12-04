#!/bin/bash
# Kopiert die Datenbank vom aktiven Node (dem mit der VIP) auf die anderen Nodes.
# Läuft jede Minute per Cron auf allen Nodes, sendet aber nur der Node mit der VIP.

VIP="192.168.0.10"
PEERS="192.168.0.11 192.168.0.12 192.168.0.13"
DB="/var/lib/smart-classroom/daten.sqlite"
TMP="/tmp/sc-sync.sqlite"

# Nie zwei Läufe gleichzeitig
exec 9>/var/lock/sc-sync.lock
flock -n 9 || exit 0

# Nur senden, wenn dieser Node gerade die VIP hat
ip -4 addr show | grep -q "inet $VIP/" || exit 0
[ -f "$DB" ] || exit 0

# Konsistente Kopie (sicher, auch während geschrieben wird)
rm -f "$TMP"
sqlite3 "$DB" ".backup '$TMP'" || { echo "$(date) Backup fehlgeschlagen"; exit 1; }

SSH="ssh -o BatchMode=yes -o ConnectTimeout=3 -o StrictHostKeyChecking=accept-new"
for p in $PEERS; do
  hostname -I | grep -qw "$p" && continue          # nicht an sich selbst
  if rsync -a -e "$SSH" "$TMP" "root@$p:/var/lib/smart-classroom/daten.sqlite.neu" 2>/dev/null; then
    $SSH "root@$p" "chown www-data:www-data /var/lib/smart-classroom/daten.sqlite.neu && mv -f /var/lib/smart-classroom/daten.sqlite.neu /var/lib/smart-classroom/daten.sqlite"
  else
    echo "$(date) $p nicht erreichbar"
  fi
done

rm -f "$TMP"
