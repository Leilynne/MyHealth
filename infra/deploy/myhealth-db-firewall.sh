#!/bin/sh
# Host firewall: Docker DNAT/SNAT can hide the original client from pg_hba.conf.
set -eu
iptables -C DOCKER-USER -p tcp -m conntrack \
  --ctorigdst 192.168.31.100 --ctorigdstport 32770 \
  ! -s 192.168.31.0/24 -m comment --comment myhealth-db-lan-only -j DROP 2>/dev/null ||
iptables -I DOCKER-USER 1 -p tcp -m conntrack \
  --ctorigdst 192.168.31.100 --ctorigdstport 32770 \
  ! -s 192.168.31.0/24 -m comment --comment myhealth-db-lan-only -j DROP
