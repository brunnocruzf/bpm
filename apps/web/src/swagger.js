import SwaggerUIBundle from 'swagger-ui-dist/swagger-ui-es-bundle.js'
import 'swagger-ui-dist/swagger-ui.css'

SwaggerUIBundle({
  dom_id: '#swagger-ui',
  url: '/api/v1/public/openapi.json',
  validatorUrl: null,
  persistAuthorization: false,
  queryConfigEnabled: false,
  supportedSubmitMethods: ['get', 'post'],
  requestInterceptor(request) {
    const url = new URL(request.url, window.location.origin)
    if (url.origin !== window.location.origin || !url.pathname.startsWith('/api/v1/public/')) {
      throw new Error('O Swagger só permite requisições à API pública deste ambiente.')
    }
    request.credentials = 'omit'
    request.redirect = 'error'
    return request
  },
})
