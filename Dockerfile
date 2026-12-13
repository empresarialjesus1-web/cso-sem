
FROM php:8.3-apache

# Activar mod_rewrite
RUN a2enmod rewrite

# Copiar el proyecto
COPY . /var/www/html/

# Permisos
RUN chown -R www-data:www-data /var/www/html

# Puerto web
EXPOSE 80

# Iniciar Apache
CMD ["apache2-foreground"]
