proxy_http_version 1.1;
proxy_set_header Connection "";
proxy_set_header Host $host;
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
# O ao vivo é uma resposta que não termina; ele mesmo dá sinal a cada 15 s.
proxy_buffering off;
proxy_read_timeout 1h;
# O serviço já manda estes; o nginx do sistema acrescenta os dele, e sairiam em dobro.
proxy_hide_header X-Frame-Options;
proxy_hide_header X-Content-Type-Options;
proxy_hide_header Referrer-Policy;
