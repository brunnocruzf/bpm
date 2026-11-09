# SPA Vue servido como estático por Nginx (sem segredos no build).
FROM node:24-alpine AS build
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
# BUILD_MODE=docker-dev (login de demonstração) | production (Entra ID)
ARG BUILD_MODE=production
# Versão da release (SemVer; ADR-0023), exibida no menu lateral; "dev" não aparece
ARG APP_VERSION=dev
ENV VITE_APP_VERSION=$APP_VERSION
RUN npx vue-tsc -b && npx vite build --mode ${BUILD_MODE}

FROM nginx:1.29-alpine
ARG APP_VERSION=dev
LABEL org.opencontainers.image.version=$APP_VERSION
COPY nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=build /app/dist /usr/share/nginx/html
