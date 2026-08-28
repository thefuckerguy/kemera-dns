#!/usr/bin/env bash

set -euo pipefail

if [[ $# -lt 1 ]]; then
  echo "Usage: offline-firewall.sh command [args...]" >&2
  exit 2
fi

state_dir="$(mktemp -d)"
restore_firewall() {
  sudo iptables-restore < "${state_dir}/iptables.rules" || true
  if [[ -s "${state_dir}/ip6tables.rules" ]]; then
    sudo ip6tables-restore < "${state_dir}/ip6tables.rules" || true
  fi
  rmdir "${state_dir}" || true
}
trap restore_firewall EXIT INT TERM

if ! command -v sudo >/dev/null || ! sudo -n true || ! command -v iptables-save >/dev/null; then
  echo "Mandatory offline CI boundary is unavailable; refusing to run security suites." >&2
  exit 1
fi

sudo iptables-save > "${state_dir}/iptables.rules"
if command -v ip6tables-save >/dev/null; then
  sudo ip6tables-save > "${state_dir}/ip6tables.rules"
else
  : > "${state_dir}/ip6tables.rules"
fi

sudo iptables -P OUTPUT DROP
sudo iptables -F OUTPUT
sudo iptables -A OUTPUT -o lo -j ACCEPT
sudo iptables -A OUTPUT -m conntrack --ctstate ESTABLISHED,RELATED -j ACCEPT
if command -v ip6tables >/dev/null; then
  sudo ip6tables -P OUTPUT DROP
  sudo ip6tables -F OUTPUT
  sudo ip6tables -A OUTPUT -o lo -j ACCEPT
  sudo ip6tables -A OUTPUT -m conntrack --ctstate ESTABLISHED,RELATED -j ACCEPT
fi

env -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u http_proxy -u https_proxy -u all_proxy "$@"
