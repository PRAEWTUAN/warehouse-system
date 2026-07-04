FROM php:8.2-apache

RUN apt-get update && apt-get install -y default-mysql-client

RUN docker-php-ext-install pdo pdo_mysql mysqli