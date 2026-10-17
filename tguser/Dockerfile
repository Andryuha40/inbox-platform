# Шлюз личного аккаунта Telegram (см. app.py). Наружу портов не открывает.
FROM python:3.12-slim

ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
WORKDIR /srv
COPY requirements.txt .
# cryptg ускоряет шифрование MTProto, но ему нужен компилятор; без него Telethon
# работает медленнее на крупных файлах, для переписки это незаметно.
RUN pip install --no-cache-dir -r requirements.txt
COPY app.py .

VOLUME ["/state", "/shared"]
CMD ["python", "app.py"]
