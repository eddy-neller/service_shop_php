vcl 4.0;

import std;

backend default {
  .host = "shop-nginx";
  .port = "80";
}

# Les conteneurs du reseau Compose peuvent invalider. L'endpoint public ne peut
# pas vider le cache ; les BAN nominaux sont emis par `app` apres un commit.
acl invalidators {
  "localhost";
  "172.16.0.0"/12;
}

sub vcl_recv {
  # BAN doit etre traite AVANT le filtre des methodes cacheables : le placer
  # apres `return (pass)` rendrait l'invalidation silencieusement inoperante.
  if (req.method == "BAN") {
    if (client.ip !~ invalidators) {
      return (synth(405, "Not allowed"));
    }

    if (!req.http.ApiPlatform-Ban-Regex) {
      return (synth(400, "ApiPlatform-Ban-Regex HTTP header must be set."));
    }

    ban("obj.http.Cache-Tags ~ " + req.http.ApiPlatform-Ban-Regex);

    return (synth(200, "Ban added"));
  }

  if (req.restarts > 0) {
    set req.hash_always_miss = true;
  }

  # Authentification et cookies ne traversent jamais le cache partage.
  if (req.http.Authorization || req.http.Cookie) {
    return (pass);
  }

  if (req.method != "GET" && req.method != "HEAD") {
    return (pass);
  }

  unset req.http.Forwarded;

  # Les erreurs suivent `Accept-Language`, et Symfony l'annonce dans `Vary` : sans normalisation,
  # chaque variante d'en-tete (`fr-FR,fr;q=0.9`, `fr,en;q=0.8`...) aurait sa propre copie du
  # catalogue. On garde la premiere langue du service citee (`translation.yaml`), sinon l'anglais.
  if (req.http.Accept-Language ~ "(?i)^(.*,)?[ ]*(en|fr)([-;, ].*)?$") {
    set req.http.Accept-Language = std.tolower(
      regsub(req.http.Accept-Language, "(?i)^(?:.*?,)?[ ]*(en|fr)(?:[-;, ].*)?$", "\1"));
  } else {
    set req.http.Accept-Language = "en";
  }
}

sub vcl_hash {
  hash_data(req.url);

  if (req.http.host) {
    hash_data(req.http.host);
  } else {
    hash_data(server.ip);
  }

  # Les CORS generes par Symfony varient aussi avec Origin.
  if (req.http.Origin) {
    hash_data(req.http.Origin);
  }

  return (lookup);
}

sub vcl_hit {
  if (obj.ttl >= 0s) {
    return (deliver);
  }

  if (std.healthy(req.backend_hint)) {
    return (restart);
  }

  if (obj.ttl + obj.grace > 0s) {
    return (deliver);
  }

  return (synth(503, "API is down"));
}

sub vcl_deliver {
  unset resp.http.url;

  # Les tags ne servent qu'au BAN, qui les lit sur l'objet stocke (`obj.http.Cache-Tags`).
  # Les livrer ferait voyager ~8 Ko d'IRIs internes vers Kong et le client a chaque page de
  # 100 elements. Meme choix que la VCL de reference d'API Platform.
  unset resp.http.Cache-Tags;
}

sub vcl_backend_response {
  # BAN-lurker-friendly URL and a short resilience window when nginx is down.
  set beresp.http.url = bereq.url;
  set beresp.grace = 1h;
}
