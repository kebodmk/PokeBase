FROM python:3.13-slim
WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY server.py .

RUN python -c "import numpy, server; image = numpy.zeros((64, 64, 3), numpy.uint8); server.ocr(image); server.ocr(image, use_det=False)"

CMD exec uvicorn server:app --host 0.0.0.0 --port ${PORT:-8080}
