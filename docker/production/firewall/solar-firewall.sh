#!/bin/sh
# Keeps the Solar containers away from this host, its other containers and the
# home network. They can still reach the internet and each other.
#
# Usage (as root): solar-firewall.sh apply | remove | status
set -eu

BRIDGE="${SOLAR_BRIDGE:-br-solar}"

remove() {
    for ipt in iptables ip6tables; do
        while $ipt -w -D DOCKER-USER -i "$BRIDGE" ! -o "$BRIDGE" -j SOLAR-EGRESS 2>/dev/null; do :; done
        while $ipt -w -D INPUT -i "$BRIDGE" -j SOLAR-HOST 2>/dev/null; do :; done
        for chain in SOLAR-EGRESS SOLAR-HOST; do
            $ipt -w -F "$chain" 2>/dev/null || true
            $ipt -w -X "$chain" 2>/dev/null || true
        done
    done
}

apply() {
    remove
    for ipt in iptables ip6tables; do
        # Docker creates DOCKER-USER; creating it first is harmless.
        $ipt -w -N DOCKER-USER 2>/dev/null || true

        $ipt -w -N SOLAR-EGRESS
        $ipt -w -A SOLAR-EGRESS -m conntrack --ctstate ESTABLISHED,RELATED -j RETURN
        if [ "$ipt" = iptables ]; then
            for net in 10.0.0.0/8 172.16.0.0/12 192.168.0.0/16 100.64.0.0/10 169.254.0.0/16; do
                $ipt -w -A SOLAR-EGRESS -d "$net" -j DROP
            done
        else
            # Solar's network has no IPv6, so nothing should leave over it.
            $ipt -w -A SOLAR-EGRESS -j DROP
        fi

        $ipt -w -N SOLAR-HOST
        $ipt -w -A SOLAR-HOST -m conntrack --ctstate ESTABLISHED,RELATED -j RETURN
        $ipt -w -A SOLAR-HOST -j DROP

        $ipt -w -I DOCKER-USER 1 -i "$BRIDGE" ! -o "$BRIDGE" -j SOLAR-EGRESS
        $ipt -w -I INPUT 1 -i "$BRIDGE" -j SOLAR-HOST
    done
}

status() {
    for ipt in iptables ip6tables; do
        echo "== $ipt"
        $ipt -w -S | grep -E 'SOLAR|DOCKER-USER' || echo "no Solar rules"
    done
}

case "${1:-}" in
    apply) apply ;;
    remove) remove ;;
    status) status ;;
    *) echo "Usage: $0 apply|remove|status" >&2; exit 2 ;;
esac
