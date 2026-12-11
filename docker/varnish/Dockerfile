FROM varnish:8-alpine

COPY conf/default.vcl /etc/varnish/default.vcl

# Varnish refuse une reponse de nginx dont un en-tete depasse `http_resp_hdr_len`
# (8 Ko par defaut) et repond 503. `Cache-Tags` liste l'IRI de chaque element d'une
# collection, ~80 octets chacun : 100 categories (`Pagination::MAX_ITEMS_PER_PAGE`)
# l'atteignent. `http_resp_size` borne l'ensemble des en-tetes et doit rester sous
# `workspace_backend` (96 Ko par defaut).
#
# Les reglages vivent dans l'image et non dans un `command:` Compose : c'est elle qui
# part en production. L'entrypoint ajoute ces arguments a sa ligne `varnishd`.
CMD ["-p", "http_resp_hdr_len=32k", "-p", "http_resp_size=64k"]
