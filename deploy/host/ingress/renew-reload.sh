#!/bin/sh
# gancho do certbot: depois de renovar, o Apache precisa recarregar para servir o certificado novo
systemctl reload apache2
