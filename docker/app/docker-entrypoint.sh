#!/bin/sh
set -e

if [ "${1#-}" != "$1" ]; then
	set -- php-fpm "$@"
fi

# En developpement, ces repertoires sont bind-montes depuis l'hote. Ils doivent
# rester ecrivable a la fois par www-data (php-fpm / worker) et par l'utilisateur
# hote. Le processus principal est supervisord : il doit donc aussi declencher
# cette preparation, pas seulement les invocations directes de PHP.
if [ "$1" = 'php-fpm' ] || [ "$1" = 'php' ] || [ "$1" = 'bin/console' ] || [ "$1" = 'supervisord' ] || [ "$1" = '/usr/bin/supervisord' ]; then
  cd /var/www
  host_uid="$(stat -c '%u' .)"

  mkdir -p var/cache var/log
  chown -R www-data:www-data var

  setfacl -R -m u:www-data:rwX -m u:"${host_uid}":rwX var
  setfacl -dR -m u:www-data:rwX -m u:"${host_uid}":rwX var
  find var -type d -exec chmod 0770 {} +
  find var -type f -exec chmod 0660 {} +

  # Plus de `public/uploads/` a preparer : les images de produit vont dans le bucket S3
  # (docs/image_storage.md).
fi

# On délègue l'exécution finale à l'entrypoint officiel de l'image PHP.
exec docker-php-entrypoint "$@"
