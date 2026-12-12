{{/*
Routing helpers: the one place that turns `global.routing` into an ingress host, an ingress path and a
public URL. Every service this chart exposes (today only Grafana) goes through them, so host mode
(own subdomain) and path mode (a prefix under a shared domain) behave the same for all of them.

Each helper takes a dict:
  routing     the routing values (`.Values.global.routing`); works from this chart and from subcharts
  pathPrefix  optional, the service's prefix in path mode; defaults to routing.pathPrefix
  host        optional, the service's host in host mode; defaults to routing.host
*/}}

{{/* The routing mode, validated: "host" or "path". */}}
{{- define "observability.routing.mode" -}}
{{- $mode := .routing.mode | default "host" -}}
{{- if not (has $mode (list "host" "path")) -}}
{{- fail (printf "global.routing.mode must be host or path, got %q" $mode) -}}
{{- end -}}
{{- $mode -}}
{{- end -}}

{{/* The service's path prefix in path mode, normalised to "/name" (leading slash, no trailing slash). */}}
{{- define "observability.routing.prefix" -}}
{{- $prefix := .pathPrefix | default .routing.pathPrefix | default "" | trimSuffix "/" -}}
{{- if not $prefix -}}
{{- fail "global.routing.pathPrefix is required in path mode and must not be /" -}}
{{- end -}}
{{- if not (hasPrefix "/" $prefix) -}}
{{- $prefix = printf "/%s" $prefix -}}
{{- end -}}
{{- $prefix -}}
{{- end -}}

{{/* The ingress host: the service's own host in host mode, the shared domain in path mode. */}}
{{- define "observability.routing.host" -}}
{{- if eq (include "observability.routing.mode" .) "path" -}}
{{- required "global.routing.domain is required when global.routing.mode is path" .routing.domain -}}
{{- else -}}
{{- required "global.routing.host is required when global.routing.mode is host" (.host | default .routing.host) -}}
{{- end -}}
{{- end -}}

{{/* The ingress path: "/" in host mode, the prefix in path mode. */}}
{{- define "observability.routing.path" -}}
{{- if eq (include "observability.routing.mode" .) "path" -}}
{{- include "observability.routing.prefix" . -}}
{{- else -}}
/
{{- end -}}
{{- end -}}

{{/* "true" when the service is served under a path prefix, else "false". */}}
{{- define "observability.routing.subPath" -}}
{{- eq (include "observability.routing.mode" .) "path" -}}
{{- end -}}

{{/* The public URL with a trailing slash, e.g. https://grafana.projects4.me/ or https://projects4.me/grafana/. */}}
{{- define "observability.routing.url" -}}
{{- $scheme := ternary "https" "http" (and .routing.tls .routing.tls.enabled | default false) -}}
{{- $path := include "observability.routing.path" . | trimSuffix "/" -}}
{{- printf "%s://%s%s/" $scheme (include "observability.routing.host" .) $path -}}
{{- end -}}

{{/*
An Ingress for one service: the configured ingress class (always set), a cert-manager cluster issuer
and one TLS secret per ingress.
Takes the routing dict above plus: name (Ingress and TLS secret name), serviceName, servicePort.
*/}}
{{- define "observability.routing.ingress" -}}
{{- $tls := and .routing.tls .routing.tls.enabled -}}
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: {{ .name }}
  {{- if $tls }}
  annotations:
    cert-manager.io/cluster-issuer: {{ required "global.routing.tls.issuer is required when TLS is enabled" .routing.tls.issuer }}
  {{- end }}
spec:
  ingressClassName: {{ .routing.ingressClassName | default "traefik" }}
  {{- if $tls }}
  tls:
  - hosts:
    - {{ include "observability.routing.host" . }}
    secretName: {{ .name }}-tls
  {{- end }}
  rules:
  - host: {{ include "observability.routing.host" . }}
    http:
      paths:
      - path: {{ include "observability.routing.path" . }}
        pathType: Prefix
        backend:
          service:
            name: {{ .serviceName }}
            port:
              number: {{ .servicePort }}
{{- end -}}
