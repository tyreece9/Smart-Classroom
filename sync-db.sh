#!/bin/bash
# Kopiert die Datenbank vom aktiven Node (dem mit der VIP) auf die anderen Nodes.
# Läuft jede Minute per Cron auf allen Nodes, sendet aber nur der Node mit der VIP.

VIP="192.168.0.10"
PEERS="192.168.0.11 192.168.0.12 192.168.0.13"
DB="/var/lib/smart-classroom/daten.sqlite"

# Nie zwei Läufe gleichzeitig
exec 9>/var/lock/sc-sync.lock
flock -n 9 || exit 0

# Nur senden, wenn dieser Node gerade die VIP hat
ip -4 addr show | grep -q "inet $VIP/" || exit 0
[ -f "$DB" ] || exit 0

# Konsistente Kopie (sicher, auch während geschrieben wird)
TMP=$(mktemp /tmp/sc-sync.XXXXXX.sqlite) || exit 1
trap 'rm -f "$TMP"' EXIT
sqlite3 "$DB" ".backup '$TMP'" || { echo "$(date) Backup fehlgeschlagen"; exit 1; }

# Neuester Messwert hier – damit nie ein neuerer Stand eines Peers überschrieben wird
# (z. B. wenn dieser Node nach einem Ausfall die VIP zurückholt, während der Peer weiter gemessen hat)
LOKAL=$(sqlite3 "$TMP" "SELECT IFNULL(MAX(zeitstempel),'') FROM messwerte;")

SSH="ssh -o BatchMode=yes -o ConnectTimeout=3 -o StrictHostKeyChecking=accept-new"
for p in $PEERS; do
  hostname -I | grep -qw "$p" && continue          # nicht an sich selbst
  REMOTE=$($SSH "root@$p" "[ -f $DB ] && sqlite3 $DB \"SELECT IFNULL(MAX(zeitstempel),'') FROM messwerte;\"" 2>/dev/null)
  if [[ "$REMOTE" > "$LOKAL" ]]; then
    echo "$(date) $p hat neuere Daten ($REMOTE > $LOKAL) – nicht überschrieben, bitte manuell zusammenführen"
    continue
  fi
  if rsync -a -e "$SSH" "$TMP" "root@$p:/var/lib/smart-classroom/daten.sqlite.neu" 2>/dev/null; then
    $SSH "root@$p" "chown www-data:www-data /var/lib/smart-classroom/daten.sqlite.neu && mv -f /var/lib/smart-classroom/daten.sqlite.neu /var/lib/smart-classroom/daten.sqlite"
  else
    echo "$(date) $p nicht erreichbar"
  fi
done
