#!/bin/bash
# Prova dell'accesso con codice via HTTP. Uso: login.sh BASE UTENTE PASSWORD "comando che stampa un codice valido"
B=$1; J=$(mktemp); J2=$(mktemp); P=$(mktemp); n=0
ok(){ if [ "$1" = "$2" ]; then n=$((n+1)); else echo "NOT OK $3: $1"; fi; }
K=$(curl -s -c $J -b $J -d log=$2 --data-urlencode "pwd=$3" --data-urlencode "redirect_to=$B/wp-admin/" -d testcookie=1 "$B/wp-login.php" | grep -o 'cvm_key" value="[^"]*' | sed 's/.*"//')
ok ${#K} 40 "password giusta: chiede il codice"
ok "$(curl -s -b $J -o /dev/null -w '%{http_code}' $B/wp-admin/)" 302 "con la sola password non si entra"
C=$(eval "$4"); cp $J $J2
s(){ curl -s -c $1 -b $1 -o $P -w '%{redirect_url}' -d cvm_key=$K -d cvm_code=$2 "$B/wp-login.php?action=cvm_2fa"; }
A=$(mktemp); s $J $C > $A & R2=$(s $J2 $C); wait
ok "$(cat $A)" "$B/wp-admin/" "primo invio"; ok "$R2" "$B/wp-admin/" "secondo invio contemporaneo"
for j in $J $J2; do ok "$(curl -s -b $j -o /dev/null -w '%{http_code}' $B/wp-admin/)" 200 "dentro"; done
J3=$(mktemp); ok "$(s $J3 $C)" "$B/wp-admin/" "invio ripetuto poco dopo"
J4=$(mktemp); ok "$(s $J4 000000)" "$B/wp-login.php" "chiave usata con altro codice"
ok "$(curl -s -b $J4 -o /dev/null -w '%{http_code}' $B/wp-admin/)" 302 "altro codice: fuori"
ok "$(curl -s -b $J -o /dev/null -w '%{redirect_url}' $B/wp-login.php)" "$B/wp-admin/" "già dentro: la pagina di login porta in bacheca"
ok "$(curl -s -o /dev/null -w '%{http_code}' $B/wp-login.php)" 200 "da fuori: modulo"
K=ffff; ok "$(s $J4 123456)" "$B/wp-login.php?cvm_scaduto=1" "chiave inventata"
# Telefono ricordato
UA="Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile/15E148 Safari/604.1"; T=$(mktemp)
pw(){ curl -s -A "$UA" -c $T -b $T -d log=$2 --data-urlencode "pwd=$3" -d testcookie=1 "$B/wp-login.php" > $P; grep -o 'cvm_key" value="[^"]*' $P | sed 's/.*"//'; }
two(){ curl -s -A "$UA" -c $1 -b $1 -o $P -w '%{redirect_url}' -d cvm_key=$2 -d cvm_code=$3 $4 "$B/wp-login.php?action=cvm_2fa"; }
page(){ curl -s -A "$UA" -c $1 -b $1 "$B/wp-login.php$2"; }
K=$(pw x "$2" "$3"); ok "$(grep -c 'name="cvm_phone"' $P)" 1 "telefono: propone di ricordarlo"
two $T $K $(eval "$4") "-d cvm_phone=1" > /dev/null; ok "$(grep -c cvm_phone $T)" 1 "telefono: cookie salvato"
grep -E "cvm_phone|^# " $T > $T.p; ok "$(grep -c logged_in $T.p)" 0 "telefono: sessione tolta"
page $T.p > $P; ok "$(grep -c user_login $P)" 0 "telefono: non chiede la password"; K=$(grep -o 'cvm_key" value="[^"]*' $P | sed 's/.*"//')
ok "$(curl -s -b $T.p -o /dev/null -w '%{http_code}' $B/wp-admin/)" 302 "telefono: senza codice non si entra"
two $T.p $K 000000 > /dev/null; ok "$(curl -s -b $T.p -o /dev/null -w '%{http_code}' $B/wp-admin/)" 302 "telefono: codice sbagliato"
E=$(mktemp); C=$(eval "$4"); ok "$(two $E $K $C)" "$B/wp-login.php?cvm_scaduto=1" "passaggio rubato senza il cookie del telefono"
two $T.p $K $C > /dev/null; ok "$(curl -s -b $T.p -o /dev/null -w '%{http_code}' $B/wp-admin/)" 200 "telefono: solo codice, dentro"
grep -E "cvm_phone|^# " $T.p > $T.q; ok "$(page $T.q '?cvm_password=1' | grep -c 'id="user_login"')" 1 "telefono: si può tornare alla password"
sed 's/\(cvm_phone.*\)./\1z/' $T.q > $T.r; ok "$(page $T.r | grep -c 'id="user_login"')" 1 "cookie alterato: password"
curl -s -c $E -b $E -d log=$2 --data-urlencode "pwd=$3" -d testcookie=1 "$B/wp-login.php" > $P; ok "$(grep -c 'name="cvm_phone"' $P)" 0 "computer: sempre password e codice"
echo "login: $n superati"
